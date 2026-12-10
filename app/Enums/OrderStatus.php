<?php

namespace App\Enums;

enum OrderStatus: string
{
    case Created = 'created';
    case Paid = 'paid';
    case InProgress = 'in_progress';
    case Submitted = 'submitted';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    /**
     * Status berikutnya yang diizinkan. Transisi yang tidak ada di sini
     * akan ditolak oleh OrderService.
     *
     * Paid → Cancelled hanya boleh terjadi setelah payment berstatus
     * `refunded`; gate tersebut ada di OrderService, bukan di enum.
     *
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Created => [self::Paid, self::Cancelled],
            self::Paid => [self::InProgress, self::Cancelled],
            self::InProgress => [self::Submitted],
            self::Submitted => [self::Completed, self::InProgress],
            self::Completed => [],
            self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    /**
     * @return array<int, string>
     */
    public function label(): string
    {
        return match ($this) {
            self::Created => 'Menunggu Pembayaran',
            self::Paid => 'Sudah Dibayar',
            self::InProgress => 'Sedang Dikerjakan',
            self::Submitted => 'Bukti Dikirim',
            self::Completed => 'Selesai',
            self::Cancelled => 'Dibatalkan',
        };
    }
}
