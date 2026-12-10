<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use InvalidArgumentException;
use RuntimeException;

/**
 * Satu-satunya tempat menghitung dan membaca snapshot biaya platform.
 *
 * Fee transaksi baru diambil dari konfigurasi backend saat transaksi dibuat.
 * Fee transaksi lama dibaca dari snapshot pada payment/order, bukan dari
 * konfigurasi terbaru, supaya perubahan konfigurasi tidak mengubah transaksi
 * yang sudah ada.
 */
class FeeService
{
    /**
     * Override hanya dipakai test murni. Aplikasi memakai config backend.
     */
    public function __construct(private readonly ?int $platformFeeOverride = null) {}

    /**
     * Hitung breakdown untuk transaksi baru. Semua nilai adalah integer rupiah.
     *
     * @return array{job_price: int, platform_fee: int, total_payment: int, tasker_entitlement: int}
     */
    public function breakdownFor(int $jobPrice): array
    {
        if ($jobPrice <= 0) {
            throw new InvalidArgumentException('Harga pekerjaan harus lebih besar dari nol.');
        }

        $platformFee = $this->platformFeeOverride ?? config('payment.platform_fee');

        if (! is_int($platformFee) || $platformFee < 0) {
            throw new RuntimeException('Konfigurasi payment.platform_fee harus integer rupiah bukan negatif.');
        }

        return [
            'job_price' => $jobPrice,
            'platform_fee' => $platformFee,
            'total_payment' => $jobPrice + $platformFee,
            'tasker_entitlement' => $jobPrice,
        ];
    }

    /**
     * @return array{job_price: int, platform_fee: int, total_payment: int, tasker_entitlement: int}
     */
    public function breakdownForOrder(Order $order): array
    {
        return $this->breakdownFor((int) $order->agreed_price);
    }

    /**
     * Baca snapshot breakdown sebuah payment. Transaksi lama yang belum punya
     * snapshot dibaca dari field yang tersedia; konfigurasi terbaru tidak
     * dipakai di sini.
     *
     * @return array{job_price: int, platform_fee: int, total_payment: int, tasker_entitlement: int, source: string}
     */
    public function snapshotForPayment(Payment $payment): array
    {
        if (! $payment->relationLoaded('order')) {
            $payment->loadMissing('order');
        }
        $stored = $payment->payload['breakdown'] ?? null;

        if (is_array($stored) && $this->isValidBreakdown($stored)) {
            return [
                'job_price' => (int) $stored['job_price'],
                'platform_fee' => (int) $stored['platform_fee'],
                'total_payment' => (int) $stored['total_payment'],
                'tasker_entitlement' => (int) $stored['tasker_entitlement'],
                'source' => 'payment_snapshot',
            ];
        }

        $jobPrice = (int) $payment->order->agreed_price;
        $platformFee = (int) ($payment->fee ?? $payment->order->platform_fee ?? 0);

        // Payment lama dibuat sebelum model fee flat. Hak Tasker pada transaksi
        // lama tetap memakai aturan lama (harga dikurangi fee yang tersimpan),
        // bukan aturan baru, agar transaksi lama tidak berubah.
        return [
            'job_price' => $jobPrice,
            'platform_fee' => $platformFee,
            'total_payment' => (int) $payment->amount,
            'tasker_entitlement' => max(0, $jobPrice - $platformFee),
            'source' => 'legacy_fields',
        ];
    }

    /**
     * Breakdown untuk ditampilkan API. Bila order sudah punya payment, snapshot
     * payment yang dipakai. Bila belum, hitungan saat ini yang dipakai karena
     * itulah yang akan ditagihkan ketika transaksi dibuat.
     *
     * @return array{job_price: int, platform_fee: int, total_payment: int, tasker_entitlement: int, source: string}
     */
    public function breakdownForDisplay(Order $order): array
    {
        if ($order->relationLoaded('latestPayment')) {
            $payment = $order->getRelation('latestPayment');

            if ($payment instanceof Payment) {
                return $this->snapshotForPayment($payment);
            }
        }

        $breakdown = $this->breakdownForOrder($order);
        $breakdown['source'] = 'current_config';

        return $breakdown;
    }

    /**
     * Hak Tasker berasal dari snapshot payment yang lunas bila tersedia.
     * Fallback ke agreed_price hanya untuk order yang belum memiliki payment
     * terverifikasi (misalnya fixture/test), bukan dari konfigurasi fee.
     */
    public function taskerEntitlementForOrder(Order $order): int
    {
        $paidPayment = $order->payments()
            ->where('status', PaymentStatus::Paid)
            ->latest('id')
            ->first();

        if ($paidPayment !== null) {
            return $this->snapshotForPayment($paidPayment)['tasker_entitlement'];
        }

        return (int) $order->agreed_price;
    }

    /**
     * @param  array<string, mixed>  $breakdown
     */
    public function isValidBreakdown(array $breakdown): bool
    {
        foreach (['job_price', 'platform_fee', 'total_payment', 'tasker_entitlement'] as $key) {
            if (! isset($breakdown[$key]) || filter_var($breakdown[$key], FILTER_VALIDATE_INT) === false) {
                return false;
            }
        }

        return (int) $breakdown['job_price'] > 0
            && (int) $breakdown['platform_fee'] >= 0
            && (int) $breakdown['total_payment'] === (int) $breakdown['job_price'] + (int) $breakdown['platform_fee']
            && (int) $breakdown['tasker_entitlement'] === (int) $breakdown['job_price'];
    }
}
