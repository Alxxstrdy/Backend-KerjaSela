<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case RefundPending = 'refund_pending';
    case Refunded = 'refunded';
    case Expired = 'expired';
    case Failed = 'failed';

    /**
     * Status yang masih bisa berubah setelah aksi/refund berjalan.
     * RefundPending sengaja tidak final: webhook/confirmation harus bisa
     * memindahkannya ke Refunded.
     */
    public function isFinal(): bool
    {
        return in_array($this, [self::Refunded, self::Expired, self::Failed], true);
    }

    /**
     * Transisi yang diizinkan.
     *
     * - expired/failed tidak bisa "hidup lagi" menjadi paid.
     * - paid hanya bisa masuk refund setelah gateway mengonfirmasi permintaan.
     * - refunded terminal; refund ganda diblokir oleh service dan idempotensi.
     *
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Pending => [self::Pending, self::Paid, self::Expired, self::Failed],
            self::Paid => [self::RefundPending, self::Refunded],
            self::RefundPending => [self::Refunded],
            self::Refunded, self::Expired, self::Failed => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Menunggu Pembayaran',
            self::Paid => 'Lunas',
            self::RefundPending => 'Refund Diproses',
            self::Refunded => 'Dikembalikan',
            self::Expired => 'Kedaluwarsa',
            self::Failed => 'Gagal',
        };
    }
}
