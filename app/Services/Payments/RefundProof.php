<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentException;
use App\Models\Payment;

/**
 * Satu-satunya tempat untuk membaca/mencocokkan bukti refund.
 *
 * Nama canonical di seluruh aplikasi adalah `refund_key`. Field lama `key`
 * hanya dibaca sebagai fallback untuk snapshot yang dibuat sebelum remediasi;
 * tidak pernah ditulis lagi.
 */
final class RefundProof
{
    /**
     * @return array<string, mixed>
     */
    public static function snapshot(Payment $payment): array
    {
        $payload = is_array($payment->payload) ? $payment->payload : [];
        $refund = $payload['refund'] ?? null;

        return is_array($refund) ? $refund : [];
    }

    public static function snapshotKey(Payment $payment): string
    {
        $refund = self::snapshot($payment);

        foreach (['refund_key', 'key'] as $field) {
            $value = $refund[$field] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return '';
    }

    public static function hasStoredKey(Payment $payment): bool
    {
        $refund = self::snapshot($payment);

        return array_key_exists('refund_key', $refund) || array_key_exists('key', $refund);
    }

    /**
     * Kunci stabil yang hanya dibuat sekali, saat snapshot refund belum ada.
     * Retry tidak pernah memanggil method ini untuk membuat kunci baru.
     */
    public static function makeKey(Payment $payment): string
    {
        return 'refund-'.$payment->id.'-'.substr(
            hash('sha256', $payment->gateway_reference.'|'.$payment->id.'|'.$payment->amount),
            0,
            16,
        );
    }

    public static function moneyEquals(mixed $value, int $expected): bool
    {
        if (is_int($value)) {
            return $value === $expected;
        }

        if (! is_string($value) || ! is_numeric($value)) {
            return false;
        }

        $amount = (float) $value;

        return is_finite($amount)
            && $amount === floor($amount)
            && (int) $amount === $expected;
    }

    /**
     * Cocokkan respons Refund API / Status API dengan klaim lokal.
     * Kunci kosong tidak pernah diterima sebagai bukti.
     *
     * @param  array<string, mixed>  $raw
     * @return array{refund_key: string, reference: string, amount: int}|null
     */
    public static function findRefund(array $raw, string $key, int $amount): ?array
    {
        if (trim($key) === '' || $amount <= 0 || ! self::rawIsSuccess($raw)) {
            return null;
        }

        return self::pickRefund($raw, $amount, $key);
    }

    /**
     * Verifikasi webhook refund terhadap jawaban Status API (server-to-server).
     * Field webhook yang tidak dilindungi signature hanya dipakai sebagai
     * pembanding, bukan sebagai bukti akhir.
     *
     * @param  array<string, mixed>  $webhook
     * @param  array<string, mixed>  $raw
     * @return array{refund_key: string, reference: string, amount: int, transaction_id: string, raw: array<string, mixed>}
     */
    public static function verifyStatus(Payment $payment, array $webhook, array $raw): array
    {
        $expectedOrder = (string) $payment->gateway_reference;
        $expectedAmount = (int) $payment->amount;
        $expectedKey = self::snapshotKey($payment);
        $webhookStatus = (string) ($webhook['transaction_status'] ?? '');
        $providerStatus = (string) ($raw['transaction_status'] ?? '');

        if ($expectedOrder === '' || $expectedAmount <= 0) {
            throw new PaymentException('Payment lokal tidak memiliki identitas/nominal yang valid untuk verifikasi refund.', 422);
        }

        $webhookOrder = (string) ($webhook['order_id'] ?? '');
        $providerOrder = (string) ($raw['order_id'] ?? '');

        if ($webhookOrder === '' || $webhookOrder !== $expectedOrder
            || $providerOrder === '' || $providerOrder !== $expectedOrder) {
            throw new PaymentException('Identitas order pada notifikasi/status provider tidak cocok dengan payment lokal.', 409, [
                'expected' => $expectedOrder,
                'webhook' => $webhookOrder,
                'provider' => $providerOrder,
            ]);
        }

        if ($webhookStatus === 'partial_refund' || $providerStatus === 'partial_refund') {
            throw new PaymentException('Refund parsial tidak diterima sebagai refund penuh.', 422);
        }

        if ($providerStatus !== '' && ! in_array($providerStatus, ['refund', 'settlement', 'capture'], true)) {
            throw new PaymentException('Status provider tidak memungkinkan verifikasi refund penuh.', 409, [
                'provider_status' => $providerStatus,
            ]);
        }

        if (! self::rawIsSuccess($raw)) {
            throw new PaymentException('Status API provider mengembalikan respons error.', 409, [
                'status_code' => (string) ($raw['status_code'] ?? ''),
            ]);
        }

        if (array_key_exists('refund_amount', $webhook)
            && ! self::moneyEquals($webhook['refund_amount'], $expectedAmount)) {
            throw new PaymentException('Nominal refund pada notifikasi tidak sesuai dengan total pembayaran.', 422);
        }

        $providerTransaction = (string) ($raw['transaction_id'] ?? '');

        if ($providerTransaction === '') {
            throw new PaymentException('Status API provider tidak menyertakan transaction_id untuk korelasi.', 409);
        }

        $localTransaction = (string) ($payment->payload['transaction_id'] ?? '');
        $webhookTransaction = (string) ($webhook['transaction_id'] ?? '');

        if (($localTransaction !== '' && $localTransaction !== $providerTransaction)
            || ($webhookTransaction !== '' && $webhookTransaction !== $providerTransaction)) {
            throw new PaymentException('Identitas transaksi provider tidak cocok dengan payment lokal.', 409, [
                'local' => $localTransaction,
                'webhook' => $webhookTransaction,
                'provider' => $providerTransaction,
            ]);
        }

        $matched = self::pickRefund(
            $raw,
            $expectedAmount,
            $expectedKey !== '' ? $expectedKey : null,
        );

        if ($matched === null) {
            throw new PaymentException(
                'Status API tidak membuktikan refund penuh dengan nominal dan/atau refund_key yang diharapkan.',
                409,
                [
                    'expected_amount' => $expectedAmount,
                    'expected_key' => $expectedKey !== '' ? $expectedKey : null,
                ],
            );
        }

        $webhookKey = (string) ($webhook['refund_key'] ?? '');

        if ($webhookKey !== '' && $webhookKey !== $matched['refund_key']) {
            throw new PaymentException('refund_key pada notifikasi tidak cocok dengan bukti Status API.', 409);
        }

        return [
            'refund_key' => $matched['refund_key'],
            'reference' => $matched['reference'],
            'amount' => $matched['amount'],
            'transaction_id' => $providerTransaction,
            'raw' => $raw,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private static function rawIsSuccess(array $raw): bool
    {
        $statusCode = (string) ($raw['status_code'] ?? '');

        // 2007 berarti refund masih diproses (post-process), bukan bukti
        // refund penuh. Status_code lain di luar 200 juga tidak diterima.
        return $statusCode === '' || $statusCode === '200';
    }

    /**
     * Midtrans menyimpan bukti refund pada `refunds[]`. Fallback field datar
     * dipertahankan untuk kompatibilitas dengan respons Refund API.
     *
     * @param  array<string, mixed>  $raw
     * @return array{refund_key: string, reference: string, amount: int}|null
     */
    private static function pickRefund(array $raw, int $amount, ?string $expectedKey): ?array
    {
        $candidates = [];
        $listed = $raw['refunds'] ?? null;

        if (is_array($listed)) {
            foreach ($listed as $entry) {
                if (is_array($entry)) {
                    $candidates[] = $entry;
                }
            }
        }

        if (array_key_exists('refund_amount', $raw) || array_key_exists('refund_key', $raw)) {
            $candidates[] = $raw;
        }

        foreach ($candidates as $candidate) {
            if (! self::moneyEquals($candidate['refund_amount'] ?? null, $amount)) {
                continue;
            }

            $key = (string) ($candidate['refund_key'] ?? '');

            if ($key === '' || ($expectedKey !== null && $key !== $expectedKey)) {
                continue;
            }

            return [
                'refund_key' => $key,
                'reference' => (string) (
                    $candidate['refund_chargeback_uuid']
                    ?? $candidate['refund_chargeback_id']
                    ?? $raw['transaction_id']
                    ?? ''
                ),
                'amount' => $amount,
            ];
        }

        return null;
    }
}
