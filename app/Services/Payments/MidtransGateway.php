<?php

namespace App\Services\Payments;

use App\Models\Payment;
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
    public function __construct()
    {
        MidtransConfig::$serverKey = (string) config('services.midtrans.server_key');
        MidtransConfig::$clientKey = (string) config('services.midtrans.client_key');
        MidtransConfig::$isProduction = (bool) config('services.midtrans.is_production');
        MidtransConfig::$isSanitized = true;
        MidtransConfig::$is3ds = true;
    }

    public function isConfigured(): bool
    {
        return filled(config('services.midtrans.server_key'));
    }

    public function createTransaction(Payment $payment): array
    {
        $payment->loadMissing('order.job', 'order.employer');

        $order = $payment->order;

        $params = [
            'transaction_details' => [
                'order_id' => $payment->gateway_reference,
                'gross_amount' => $payment->amount,
            ],
            'item_details' => [[
                'id' => 'JOB-'.$order->job_id,
                'price' => $payment->amount,
                'quantity' => 1,
                'name' => Str::limit((string) $order->job?->title, 50),
            ]],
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
        $raw = (array) Transaction::status($payment->gateway_reference);

        return [
            'status' => (string) ($raw['transaction_status'] ?? ''),
            'method' => isset($raw['payment_type']) ? (string) $raw['payment_type'] : null,
            'raw' => $raw,
        ];
    }

    /**
     * Midtrans mengirim signature_key = SHA512(order_id + status_code +
     * gross_amount + server_key).
     *
     * @param  array<string, mixed>  $payload
     */
    public function verifySignature(array $payload): bool
    {
        $serverKey = (string) config('services.midtrans.server_key');

        if ($serverKey === '') {
            return false;
        }

        $expected = hash('sha512', implode('', [
            (string) ($payload['order_id'] ?? ''),
            (string) ($payload['status_code'] ?? ''),
            (string) ($payload['gross_amount'] ?? ''),
            $serverKey,
        ]));

        return hash_equals($expected, (string) ($payload['signature_key'] ?? ''));
    }
}
