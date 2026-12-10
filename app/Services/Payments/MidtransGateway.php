<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentException;
use App\Models\Payment;
use App\Support\MidtransEnvironment;
use Illuminate\Support\Str;
use Midtrans\Config as MidtransConfig;
use Midtrans\Snap;
use Midtrans\Transaction;

/**
 * Pembungkus tipis SDK Midtrans (Snap) agar sisa aplikasi tidak bergantung
 * langsung pada kelas SDK dan mudah diganti gateway lain di masa depan.
 */
class MidtransGateway implements PaymentGatewayContract
{
    public function isConfigured(): bool
    {
        return MidtransEnvironment::validationError() === null;
    }

    public function createTransaction(Payment $payment): array
    {
        $this->assertConfigured();

        $payment->loadMissing('order.job', 'order.employer');

        $order = $payment->order;
        $breakdown = $payment->payload['breakdown'] ?? null;
        $jobPrice = is_array($breakdown) && isset($breakdown['job_price'])
            ? (int) $breakdown['job_price']
            : (int) $payment->amount;
        $platformFee = is_array($breakdown) && isset($breakdown['platform_fee'])
            ? (int) $breakdown['platform_fee']
            : 0;

        $items = [[
            'id' => 'JOB-'.$order->job_id,
            'price' => $jobPrice,
            'quantity' => 1,
            'name' => Str::limit((string) $order->job?->title, 50),
        ]];

        if ($platformFee > 0) {
            $items[] = [
                'id' => 'PLATFORM-FEE-'.$order->id,
                'price' => $platformFee,
                'quantity' => 1,
                'name' => 'Biaya platform KerjaSela',
            ];
        }

        $params = [
            'transaction_details' => [
                'order_id' => $payment->gateway_reference,
                'gross_amount' => $payment->amount,
            ],
            'item_details' => $items,
            'customer_details' => [
                'first_name' => Str::limit((string) $order->employer?->name, 50),
                'email' => $order->employer?->email,
            ],
        ];

        $finishUrl = config('services.midtrans.finish_url');

        if (filled($finishUrl)) {
            $params['callbacks'] = ['finish' => $finishUrl];
        }

        $result = Snap::createTransaction($params);

        return [
            'reference' => $payment->gateway_reference,
            'redirect_url' => (string) $result->redirect_url,
            'token' => isset($result->token) ? (string) $result->token : null,
            'expires_at' => null,
        ];
    }

    public function fetchStatus(Payment $payment): array
    {
        $this->assertConfigured();

        $raw = (array) Transaction::status($payment->gateway_reference);

        return [
            'status' => (string) ($raw['transaction_status'] ?? ''),
            'method' => isset($raw['payment_type']) ? (string) $raw['payment_type'] : null,
            'raw' => $raw,
        ];
    }

    /**
     * Ajukan refund penuh via Core API Midtrans. `refund_key` adalah id
     * idempotensi merchant; retry wajib memakai kunci yang sama.
     *
     * @param  array{refund_key: string, amount: int, reason: string, target?: string}  $refund
     * @return array<string, mixed>
     */
    public function refund(Payment $payment, array $refund): array
    {
        $this->assertConfigured();

        $key = isset($refund['refund_key']) && is_string($refund['refund_key'])
            ? trim($refund['refund_key'])
            : '';

        if ($key === '') {
            throw new PaymentException('refund_key wajib diisi sebelum Midtrans refund dipanggil.', 422);
        }

        if ($key !== $refund['refund_key']) {
            throw new PaymentException('refund_key mengandung spasi yang tidak diharapkan.', 422);
        }

        // Midtrans mewajibkan transaction_id untuk GoPay Static QRIS. Untuk
        // transaksi lain, gateway_reference (order_id) juga diterima.
        $target = isset($refund['target']) && $refund['target'] !== ''
            ? (string) $refund['target']
            : $payment->gateway_reference;

        return (array) Transaction::refund($target, [
            'refund_key' => $key,
            'amount' => (int) $refund['amount'],
            'reason' => Str::limit($refund['reason'], 255),
        ]);
    }

    /**
     * Midtrans mengirim signature_key = SHA512(order_id + status_code +
     * gross_amount + secret). Sejak 28 Oct 2026 secret tersebut adalah
     * Signature Secret Key; Server Key tetap diterima hanya sebagai fallback
     * legacy bila tidak ada Signature Secret Key yang dikonfigurasi.
     *
     * @param  array<string, mixed>  $payload
     */
    public function verifySignature(array $payload): bool
    {
        if (! $this->isConfigured()) {
            report(new \RuntimeException('Midtrans notification configuration is incomplete or inconsistent.'));

            return false;
        }

        foreach (['order_id', 'status_code', 'gross_amount', 'signature_key'] as $field) {
            if (! isset($payload[$field]) || ! is_string($payload[$field])) {
                return false;
            }
        }

        $secrets = MidtransEnvironment::signatureSecrets();

        if ($secrets === []) {
            $secrets = [(string) config('services.midtrans.server_key')];
        }

        $input = (string) $payload['order_id']
            .(string) $payload['status_code']
            .(string) $payload['gross_amount'];
        $received = strtolower((string) $payload['signature_key']);

        foreach ($secrets as $secret) {
            $expected = strtolower(hash('sha512', $input.$secret));

            if (hash_equals($expected, $received)) {
                return true;
            }
        }

        return false;
    }

    private function assertConfigured(): void
    {
        MidtransEnvironment::assertReady();

        MidtransConfig::$serverKey = (string) config('services.midtrans.server_key');
        MidtransConfig::$clientKey = (string) config('services.midtrans.client_key');
        MidtransConfig::$isProduction = MidtransEnvironment::isProduction();
        MidtransConfig::$isSanitized = true;
        MidtransConfig::$is3ds = true;
    }
}
