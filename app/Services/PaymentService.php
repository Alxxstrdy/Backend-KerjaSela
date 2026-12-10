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
use App\Services\Payments\RefundProof;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class PaymentService
{
    public function __construct(
        private readonly PaymentGatewayContract $gateway,
        private readonly OrderService $orderService,
        private readonly FeeService $feeService,
    ) {}

    /**
     * Ambil transaksi yang masih menunggu, atau buat yang baru.
     *
     * Order dikunci saat pembuatan agar dua request bersamaan tidak membuat
     * dua transaksi gateway. Pemanggilan berulang setelah transaksi ada
     * mengembalikan payment yang sama.
     */
    public function createForOrder(Order $order): Payment
    {
        $result = DB::transaction(function () use ($order): array {
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->ensureOrderIsPayable($lockedOrder);

            $existing = $this->pendingPayment($lockedOrder);

            if ($existing !== null) {
                return ['payment' => $existing];
            }

            if (! $this->gateway->isConfigured()) {
                throw new PaymentException(
                    'Payment gateway belum dikonfigurasi. Periksa MIDTRANS_ENVIRONMENT, MIDTRANS_SERVER_KEY, dan MIDTRANS_CLIENT_KEY untuk Sandbox.',
                    503,
                );
            }

            $breakdown = $this->feeService->breakdownForOrder($lockedOrder);

            // Order lama mungkin masih menyimpan fee persentase. Karena transaksi
            // baru belum ada, snapshot order diselaraskan dengan tagihan baru.
            if ((int) $lockedOrder->platform_fee !== $breakdown['platform_fee']) {
                $lockedOrder->update(['platform_fee' => $breakdown['platform_fee']]);
            }

            $payment = Payment::create([
                'order_id' => $lockedOrder->id,
                'gateway' => PaymentGateway::Midtrans,
                'gateway_reference' => 'FB-'.$lockedOrder->id.'-'.Str::upper(Str::random(10)),
                'status' => PaymentStatus::Pending,
                'amount' => $breakdown['total_payment'],
                'fee' => $breakdown['platform_fee'],
                'payload' => ['breakdown' => $breakdown],
                'expires_at' => now()->addDay(),
            ]);

            try {
                $transaction = $this->gateway->createTransaction($payment);
            } catch (Throwable $e) {
                $payment->update([
                    'status' => PaymentStatus::Failed,
                    'payload' => [
                        'breakdown' => $breakdown,
                        'error' => $e->getMessage(),
                    ],
                ]);

                return ['payment' => $payment->fresh(), 'error' => $e->getMessage()];
            }

            $payment->update([
                'payload' => [
                    'breakdown' => $breakdown,
                    'redirect_url' => $transaction['redirect_url'],
                    'token' => $transaction['token'],
                ],
            ]);

            return ['payment' => $payment->fresh()];
        });

        if (isset($result['error'])) {
            throw new PaymentException('Gagal membuat transaksi ke Midtrans: '.$result['error'], 502);
        }

        return $result['payment'];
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
     * Untuk refund, signature saja tidak cukup: bukti refund diambil ulang
     * melalui Status API sebelum status lokal berubah. Event disimpan lebih
     * dulu agar kegagalan verifikasi tetap diaudit, tetapi processed_at hanya
     * ditulis setelah validasi dan perubahan status berhasil.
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

        $isRefund = in_array(
            (string) ($payload['transaction_status'] ?? ''),
            ['refund', 'partial_refund'],
            true,
        );

        // Untuk notifikasi pembayaran biasa, nominal yang salah ditolak
        // sebelum event dibuat. Event refund sengaja dibuat lebih dulu agar
        // kegagalan verifikasi server-to-server tetap diaudit.
        if (! $isRefund) {
            $this->ensureAmountMatches($payment, $payload);
        }

        $eventKey = $this->eventKey($payload);
        $eventId = $this->claimNotificationEvent($payment, $payload, $eventKey);

        if ($eventId === null) {
            return $payment->fresh() ?? $payment;
        }

        $verified = null;

        try {
            if ($isRefund) {
                $verified = $this->verifyRefundWithGateway($payment, $payload, $eventId);
            }

            return $this->applyNotification($payment, $payload, $verified, $eventId);
        } catch (PaymentException $e) {
            $this->recordNotificationFailure($eventId, $e->getMessage(), $e->context, $verified);

            throw $e;
        } catch (Throwable $e) {
            report($e);
            $wrapped = new PaymentException('Notifikasi gagal diproses: '.$e->getMessage(), 502);

            $this->recordNotificationFailure($eventId, $wrapped->getMessage(), $wrapped->context, $verified);

            throw $wrapped;
        }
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
        $payment = DB::transaction(function () use ($order): Payment {
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->ensureOrderIsPayable($lockedOrder);

            $breakdown = $this->feeService->breakdownForOrder($lockedOrder);

            if ((int) $lockedOrder->platform_fee !== $breakdown['platform_fee']) {
                $lockedOrder->update(['platform_fee' => $breakdown['platform_fee']]);
            }

            $payment = Payment::create([
                'order_id' => $lockedOrder->id,
                'gateway' => PaymentGateway::Midtrans,
                'gateway_reference' => 'SIM-'.$lockedOrder->id.'-'.Str::upper(Str::random(10)),
                'status' => PaymentStatus::Paid,
                'method' => 'simulation',
                'amount' => $breakdown['total_payment'],
                'fee' => $breakdown['platform_fee'],
                'payload' => [
                    'breakdown' => $breakdown,
                    'simulated' => true,
                ],
                'paid_at' => now(),
            ]);

            $this->markOrderPaid($payment, $lockedOrder);

            return $payment;
        });

        return $payment->fresh();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{refund_key: string, reference: string, amount: int, transaction_id: string, raw: array<string, mixed>}
     */
    private function verifyRefundWithGateway(Payment $payment, array $payload, int $eventId): array
    {
        try {
            $status = $this->gateway->fetchStatus($payment);
        } catch (Throwable $e) {
            throw new PaymentException(
                'Gagal memverifikasi refund ke Status API gateway: '.$e->getMessage(),
                502,
                ['gateway_error' => $e->getMessage()],
            );
        }

        $raw = is_array($status['raw'] ?? null) ? $status['raw'] : [];

        try {
            return RefundProof::verifyStatus($payment, $payload, $raw);
        } catch (PaymentException $e) {
            throw new PaymentException(
                'Verifikasi refund gateway gagal: '.$e->getMessage(),
                $e->status,
                array_merge($e->context, [
                    'gateway_status' => (string) ($raw['transaction_status'] ?? ''),
                    'gateway_refund_amount' => $raw['refund_amount'] ?? null,
                    'event_id' => $eventId,
                ]),
            );
        }
    }

    /**
     * Event webhook dibuat/dikunci di transaksi singkat. Event yang sudah
     * diproses langsung dianggap duplikat; event gagal tetap tersimpan dengan
     * processed_at = null untuk retry yang aman.
     *
     * @param  array<string, mixed>  $payload
     */
    private function claimNotificationEvent(Payment $payment, array $payload, string $eventKey): ?int
    {
        return DB::transaction(function () use ($payment, $payload, $eventKey): ?int {
            $event = PaymentEvent::query()
                ->where('event_key', $eventKey)
                ->lockForUpdate()
                ->first();

            if ($event === null) {
                try {
                    $event = PaymentEvent::query()->create([
                        'payment_id' => $payment->id,
                        'gateway' => PaymentGateway::Midtrans,
                        'event_key' => $eventKey,
                        'event_type' => Str::limit((string) ($payload['transaction_status'] ?? ''), 50),
                        'payload' => $payload,
                        'processed_at' => null,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    $event = PaymentEvent::query()
                        ->where('event_key', $eventKey)
                        ->lockForUpdate()
                        ->firstOrFail();
                }
            }

            if ((int) $event->payment_id !== (int) $payment->id) {
                throw new PaymentException('Event pembayaran tidak cocok dengan transaksi ini.', 409);
            }

            if ($event->processed_at !== null) {
                return null;
            }

            $event->forceFill([
                'payload' => array_merge(is_array($event->payload) ? $event->payload : [], [
                    'outcome' => 'claimed',
                    'claimed_at' => now()->toIso8601String(),
                ]),
            ])->save();

            return (int) $event->id;
        });
    }

    /**
     * Terapkan status di transaksi singkat. Verifikasi server-to-server sudah
     * selesai di luar transaksi ini untuk event refund.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $verified
     */
    private function applyNotification(Payment $payment, array $payload, ?array $verified, int $eventId): Payment
    {
        return DB::transaction(function () use ($payment, $payload, $verified, $eventId): Payment {
            $event = PaymentEvent::query()->whereKey($eventId)->lockForUpdate()->firstOrFail();

            if ($event->processed_at !== null) {
                return $payment->fresh() ?? $payment;
            }

            /** @var Payment $locked */
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $this->ensureAmountMatches($locked, $payload);

            $gatewayStatus = (string) ($payload['transaction_status'] ?? '');
            $applyPayload = $payload;

            if ($verified !== null) {
                // Status lokal hanya memakai bukti Status API, bukan field
                // webhook yang tidak dilindungi signature.
                $gatewayStatus = 'refund';
                $applyPayload['transaction_status'] = 'refund';
                $applyPayload['transaction_id'] = $verified['transaction_id'];
                $applyPayload['refund_amount'] = $verified['amount'];
                $applyPayload['refund_key'] = $verified['refund_key'];
                $applyPayload['refund_verified_by'] = 'status_api';
                $applyPayload['refund_verified_at'] = now()->toIso8601String();
            }

            $updated = $this->applyStatus(
                $locked,
                $gatewayStatus,
                isset($applyPayload['payment_type']) ? (string) $applyPayload['payment_type'] : null,
                $applyPayload,
            );

            $event->forceFill([
                'payload' => array_merge(is_array($event->payload) ? $event->payload : [], [
                    'outcome' => 'processed',
                    'verification' => $verified === null ? null : [
                        'source' => 'status_api',
                        'refund_key' => $verified['refund_key'],
                        'amount' => $verified['amount'],
                    ],
                    'processed_at' => now()->toIso8601String(),
                ]),
                'processed_at' => now(),
            ])->save();

            return $updated;
        });
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>|null  $verified
     */
    private function recordNotificationFailure(
        int $eventId,
        string $error,
        array $context,
        ?array $verified,
    ): void {
        try {
            DB::transaction(function () use ($eventId, $error, $context, $verified): void {
                $event = PaymentEvent::query()->whereKey($eventId)->lockForUpdate()->first();

                if ($event === null) {
                    return;
                }

                $event->forceFill([
                    'payload' => array_merge(is_array($event->payload) ? $event->payload : [], [
                        'outcome' => 'failed',
                        'stage' => $verified === null ? 'verification' : 'apply',
                        'error' => $error,
                        'context' => $context,
                        'verification' => $verified,
                        'last_failed_at' => now()->toIso8601String(),
                    ]),
                ])->save();
            });
        } catch (Throwable $auditError) {
            // Jangan menelan exception verifikasi asli karena audit gagal.
            report($auditError);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyStatus(Payment $payment, string $gatewayStatus, ?string $method, array $payload): Payment
    {
        return DB::transaction(function () use ($payment, $gatewayStatus, $method, $payload): Payment {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $status = $this->mapStatus($gatewayStatus, $payload);

            // Notifikasi lama untuk payment yang sudah lunas tidak boleh
            // mengulang efek samping. Refund adalah satu-satunya pengecualian.
            if ($locked->status === PaymentStatus::Paid && $status !== PaymentStatus::Refunded) {
                return $locked;
            }

            if ($locked->status === PaymentStatus::RefundPending && $status !== PaymentStatus::Refunded) {
                return $locked;
            }

            if ($locked->status === $status) {
                return $locked;
            }

            // Response gateway juga divalidasi terhadap tagihan yang tersimpan,
            // bukan dipercaya begitu saja.
            if (array_key_exists('gross_amount', $payload)) {
                $this->ensureAmountMatches($locked, $payload);
            }

            if (! $locked->status->canTransitionTo($status)) {
                throw new PaymentException('Transisi status pembayaran tidak valid.', 409, [
                    'from' => $locked->status->value,
                    'to' => $status->value,
                ]);
            }

            $lockedOrder = null;

            if (in_array($status, [PaymentStatus::Paid, PaymentStatus::Refunded], true)) {
                // Kunci order sebelum mengubah payment agar concurrency dengan
                // cancel memakai urutan kunci payment → order yang sama.
                $lockedOrder = Order::whereKey($locked->order_id)->lockForUpdate()->firstOrFail();
            }

            // Jangan timpa snapshot breakdown yang dibuat saat transaksi.
            $mergedPayload = $payload;
            $existingBreakdown = $locked->payload['breakdown'] ?? null;

            if (is_array($existingBreakdown)) {
                $mergedPayload['breakdown'] = $existingBreakdown;
            }

            $existingRefund = $locked->payload['refund'] ?? null;

            if ($status === PaymentStatus::Refunded) {
                $refund = is_array($existingRefund) ? $existingRefund : [];
                $verifiedKey = isset($payload['refund_verified_by'])
                    ? (string) ($payload['refund_key'] ?? '')
                    : '';
                $storedKey = isset($refund['refund_key']) && is_string($refund['refund_key'])
                    ? $refund['refund_key']
                    : '';

                if ($verifiedKey === '' && $storedKey === '') {
                    throw new PaymentException('Refund tidak memiliki refund_key yang dapat dikorelasi.', 422);
                }

                $refund['refund_key'] = $verifiedKey !== '' ? $verifiedKey : $storedKey;
                unset($refund['key']);
                $refund['status'] = 'confirmed';
                $refund['amount'] = (int) $locked->amount;
                $refund['gateway_reference'] = (string) ($refund['refund_key'] ?? '');
                $refund['confirmed_at'] = now()->toIso8601String();
                $refund['in_flight'] = false;
                $refund['verified_by'] = isset($payload['refund_verified_by'])
                    ? (string) $payload['refund_verified_by']
                    : 'legacy';
                $mergedPayload['refund'] = $refund;
            } elseif (is_array($existingRefund)) {
                $mergedPayload['refund'] = $existingRefund;
            }

            $attributes = [
                'status' => $status,
                'payload' => $mergedPayload,
            ];

            if ($method !== null) {
                $attributes['method'] = $method;
            }

            if ($status === PaymentStatus::Paid) {
                $attributes['paid_at'] = now();
            }

            $locked->update($attributes);

            if ($status === PaymentStatus::Paid && $lockedOrder !== null) {
                $this->markOrderPaid($locked, $lockedOrder);
            }

            if ($status === PaymentStatus::Refunded && $lockedOrder !== null) {
                $this->cancelOrderAfterRefund($lockedOrder);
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
            'refund' => PaymentStatus::Refunded,
            // Kebijakan yang disetujui hanya refund 100%. Refund parsial
            // ditolak supaya tidak pernah dibaca sebagai pelunasan refund.
            'partial_refund' => throw new PaymentException(
                'Refund parsial tidak didukung oleh kebijakan ini.',
                422,
            ),
            default => PaymentStatus::Pending,
        };
    }

    private function cancelOrderAfterRefund(Order $order): void
    {
        if ($order->status === OrderStatus::Cancelled) {
            return;
        }

        if ($order->started_at !== null
            || ! in_array($order->status, [OrderStatus::Created, OrderStatus::Paid], true)) {
            throw new PaymentException(
                'Refund tidak diproses karena Tasker sudah memulai pekerjaan.',
                409,
                ['order_status' => $order->status->value],
            );
        }

        $this->orderService->transition(
            $order,
            OrderStatus::Cancelled,
            $order->employer,
            'Refund penuh dikonfirmasi oleh payment gateway.',
        );
    }

    private function markOrderPaid(Payment $payment, ?Order $lockedOrder = null): void
    {
        $order = $lockedOrder ?? Order::whereKey($payment->order_id)->lockForUpdate()->firstOrFail();

        if ($order->status === OrderStatus::Paid) {
            return;
        }

        if ($order->status !== OrderStatus::Created) {
            throw new PaymentException('Order tidak lagi menunggu pembayaran, status pembayaran tidak diubah.', 409, [
                'order_status' => $order->status->value,
            ]);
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
     * Nominal notifikasi harus sama persis dengan total tagihan backend.
     * String numerik dari provider masih diterima, tetapi perhitungan uang
     * aplikasi tetap integer rupiah.
     *
     * @param  array<string, mixed>  $payload
     */
    private function ensureAmountMatches(Payment $payment, array $payload): void
    {
        $grossAmount = $payload['gross_amount'] ?? null;

        if ($grossAmount === null || $grossAmount === '') {
            return;
        }

        if (! is_int($grossAmount) && ! is_string($grossAmount)) {
            throw new PaymentException('Nominal notifikasi tidak valid.', 422);
        }

        if (! is_numeric($grossAmount)) {
            throw new PaymentException('Nominal notifikasi tidak valid.', 422);
        }

        $notifiedAmount = (float) $grossAmount;

        if (! is_finite($notifiedAmount)
            || $notifiedAmount !== floor($notifiedAmount)
            || (int) $notifiedAmount !== (int) $payment->amount) {
            throw new PaymentException('Nominal notifikasi tidak sesuai dengan total tagihan.', 422);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function eventKey(array $payload): string
    {
        $parts = [
            (string) ($payload['order_id'] ?? ''),
            (string) ($payload['transaction_id'] ?? ''),
            (string) ($payload['transaction_status'] ?? ''),
            (string) ($payload['status_code'] ?? ''),
            strtolower((string) ($payload['signature_key'] ?? '')),
        ];

        // Event refund dibedakan berdasarkan refund_key agar duplikat webhook
        // tidak membuat status/kredit ganda, sementara refund baru dengan key
        // berbeda tetap tercatat sebagai event terpisah.
        if (in_array($payload['transaction_status'] ?? '', ['refund', 'partial_refund'], true)) {
            $parts[] = (string) ($payload['refund_key'] ?? '');
        }

        return hash('sha256', implode('|', $parts));
    }
}
