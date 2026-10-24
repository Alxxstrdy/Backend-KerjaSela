<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Exceptions\PaymentException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Services\Payments\PaymentGatewayContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class PaymentService
{
    public function __construct(
        private readonly PaymentGatewayContract $gateway,
        private readonly OrderService $orderService,
    ) {}

    /**
     * Ambil transaksi yang masih menunggu, atau buat yang baru.
     *
     * Pemanggilan berulang dari frontend tidak membuat transaksi ganda.
     */
    public function createForOrder(Order $order): Payment
    {
        $this->ensureOrderIsPayable($order);

        $existing = $this->pendingPayment($order);

        if ($existing !== null) {
            return $existing;
        }

        if (! $this->gateway->isConfigured()) {
            throw new PaymentException(
                'Payment gateway belum dikonfigurasi. Isi MIDTRANS_SERVER_KEY dan MIDTRANS_CLIENT_KEY di .env.',
                503,
            );
        }

        $payment = Payment::create([
            'order_id' => $order->id,
            'gateway' => PaymentGateway::Midtrans,
            'gateway_reference' => 'FB-'.$order->id.'-'.Str::upper(Str::random(10)),
            'status' => PaymentStatus::Pending,
            'amount' => (int) $order->agreed_price,
            'expires_at' => now()->addDay(),
        ]);

        try {
            $transaction = $this->gateway->createTransaction($payment);
        } catch (Throwable $e) {
            $payment->update([
                'status' => PaymentStatus::Failed,
                'payload' => ['error' => $e->getMessage()],
            ]);

            throw new PaymentException('Gagal membuat transaksi ke Midtrans: '.$e->getMessage(), 502);
        }

        $payment->update([
            'payload' => [
                'redirect_url' => $transaction['redirect_url'],
                'token' => $transaction['token'],
            ],
        ]);

        return $payment->fresh();
    }

    /**
     * Sinkronkan status transaksi yang masih menggantung dengan bertanya
     * langsung ke gateway. Dipakai untuk polling frontend saat webhook belum
     * bisa menjangkau server lokal.
     */
    public function syncStatus(Payment $payment): Payment
    {
        if ($payment->status !== PaymentStatus::Pending || ! $this->gateway->isConfigured()) {
            return $payment;
        }

        try {
            $status = $this->gateway->fetchStatus($payment);
        } catch (Throwable) {
            return $payment;
        }

        return $this->applyStatus($payment, $status['status'], $status['method'], $status['raw']);
    }

    /**
     * Proses notifikasi (webhook) dari Midtrans secara idempoten.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleNotification(array $payload): Payment
    {
        $reference = (string) ($payload['order_id'] ?? '');

        $payment = Payment::query()
            ->where('gateway', PaymentGateway::Midtrans)
            ->where('gateway_reference', $reference)
            ->first();

        if ($payment === null) {
            throw new PaymentException('Transaksi dengan order_id tersebut tidak dikenal.', 404);
        }

        $event = PaymentEvent::query()->createOrFirst(
            ['event_key' => $this->eventKey($payload)],
            [
                'payment_id' => $payment->id,
                'gateway' => PaymentGateway::Midtrans,
                'event_type' => $payload['transaction_status'] ?? null,
                'payload' => $payload,
                'processed_at' => now(),
            ],
        );

        if (! $event->wasRecentlyCreated) {
            return $payment->fresh();
        }

        $this->ensureAmountMatches($payment, $payload);

        return $this->applyStatus(
            $payment,
            (string) ($payload['transaction_status'] ?? ''),
            isset($payload['payment_type']) ? (string) $payload['payment_type'] : null,
            $payload,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function verifySignature(array $payload): bool
    {
        return $this->gateway->verifySignature($payload);
    }

    public function isGatewayConfigured(): bool
    {
        return $this->gateway->isConfigured();
    }

    public function latestForOrder(Order $order): ?Payment
    {
        return $order->payments()->first();
    }

    /**
     * Tandai order lunas tanpa gateway. Hanya dipakai pada mode simulasi
     * (PAYMENT_SIMULATION=true) supaya frontend bisa diuji tanpa kredensial.
     */
    public function simulatePayment(Order $order): Payment
    {
        $this->ensureOrderIsPayable($order);

        $payment = Payment::create([
            'order_id' => $order->id,
            'gateway' => PaymentGateway::Midtrans,
            'gateway_reference' => 'SIM-'.$order->id.'-'.Str::upper(Str::random(10)),
            'status' => PaymentStatus::Paid,
            'method' => 'simulation',
            'amount' => (int) $order->agreed_price,
            'payload' => ['simulated' => true],
            'paid_at' => now(),
        ]);

        $this->markOrderPaid($payment);

        return $payment->fresh();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyStatus(Payment $payment, string $gatewayStatus, ?string $method, array $payload): Payment
    {
        return DB::transaction(function () use ($payment, $gatewayStatus, $method, $payload): Payment {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === PaymentStatus::Paid) {
                return $locked;
            }

            $status = $this->mapStatus($gatewayStatus, $payload);

            $attributes = [
                'status' => $status,
                'payload' => $payload,
            ];

            if ($method !== null) {
                $attributes['method'] = $method;
            }

            if ($status === PaymentStatus::Paid) {
                $attributes['paid_at'] = now();
            }

            $locked->update($attributes);

            if ($status === PaymentStatus::Paid) {
                $this->markOrderPaid($locked);
            }

            return $locked->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function mapStatus(string $gatewayStatus, array $payload): PaymentStatus
    {
        return match ($gatewayStatus) {
            'capture' => ($payload['fraud_status'] ?? null) === 'challenge'
                ? PaymentStatus::Pending
                : PaymentStatus::Paid,
            'settlement' => PaymentStatus::Paid,
            'pending' => PaymentStatus::Pending,
            'expire' => PaymentStatus::Expired,
            'deny', 'cancel', 'failure' => PaymentStatus::Failed,
            'refund', 'partial_refund' => PaymentStatus::Refunded,
            default => PaymentStatus::Pending,
        };
    }

    private function markOrderPaid(Payment $payment): void
    {
        $order = $payment->order()->with('employer')->firstOrFail();

        if ($order->status !== OrderStatus::Created) {
            return;
        }

        $this->orderService->transition(
            $order,
            OrderStatus::Paid,
            $order->employer,
            'Pembayaran terkonfirmasi oleh Midtrans.',
        );
    }

    private function ensureOrderIsPayable(Order $order): void
    {
        if ($order->status !== OrderStatus::Created) {
            throw new PaymentException('Order ini tidak sedang menunggu pembayaran.', 422, [
                'status' => $order->status->value,
            ]);
        }
    }

    private function pendingPayment(Order $order): ?Payment
    {
        return $order->payments()
            ->where('status', PaymentStatus::Pending)
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->first();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function ensureAmountMatches(Payment $payment, array $payload): void
    {
        $grossAmount = (string) ($payload['gross_amount'] ?? '');

        if ($grossAmount === '') {
            return;
        }

        if ((int) round((float) $grossAmount) !== $payment->amount) {
            throw new PaymentException('Nominal notifikasi tidak sesuai dengan nominal tagihan.', 422);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function eventKey(array $payload): string
    {
        return hash('sha256', implode('|', [
            (string) ($payload['order_id'] ?? ''),
            (string) ($payload['transaction_id'] ?? ''),
            (string) ($payload['transaction_status'] ?? ''),
            (string) ($payload['status_code'] ?? ''),
            (string) ($payload['signature_key'] ?? ''),
        ]));
    }
}
