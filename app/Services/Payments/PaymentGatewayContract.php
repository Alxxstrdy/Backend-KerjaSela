<?php

namespace App\Services\Payments;

use App\Models\Payment;

interface PaymentGatewayContract
{
    /**
     * Buat transaksi pembayaran di sisi gateway.
     *
     * @return array{reference: string, redirect_url: string, token: ?string, expires_at: ?string}
     */
    public function createTransaction(Payment $payment): array;

    /**
     * Ambil status transaksi terbaru langsung dari gateway.
     *
     * @return array{status: string, method: ?string, raw: array<string, mixed>}
     */
    public function fetchStatus(Payment $payment): array;

    /**
     * Verifikasi tanda tangan notifikasi yang dikirim gateway.
     *
     * @param  array<string, mixed>  $payload
     */
    public function verifySignature(array $payload): bool;

    /**
     * Apakah kredensial gateway sudah diisi sehingga transaksi bisa dibuat.
     */
    public function isConfigured(): bool;
}
