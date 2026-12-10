<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;

/**
 * Policy ini hanya memeriksa sisi yang berhak atas sebuah order.
 * Validasi transisi status dilakukan di OrderService dan menghasilkan
 * respons 422 (bukan 403) supaya frontend bisa menampilkan alasannya.
 */
class OrderPolicy
{
    public function view(User $user, Order $order): bool
    {
        return $this->isParticipant($user, $order);
    }

    public function start(User $user, Order $order): bool
    {
        // Hanya pekerja yang boleh memulai. Validasi status tetap di
        // OrderService agar transisi ilegal menghasilkan 422 yang informatif.
        return $user->id === $order->worker_id;
    }

    /**
     * Permintaan revisi adalah aksi eksplisit pemberi kerja, bukan overload
     * dari endpoint "start" yang dipakai pekerja.
     */
    public function requestRevision(User $user, Order $order): bool
    {
        return $user->id === $order->employer_id;
    }

    public function pay(User $user, Order $order): bool
    {
        return $user->id === $order->employer_id;
    }

    public function submit(User $user, Order $order): bool
    {
        return $user->id === $order->worker_id;
    }

    public function approve(User $user, Order $order): bool
    {
        return $user->id === $order->employer_id;
    }

    public function cancel(User $user, Order $order): bool
    {
        // Hanya Client/employer yang berhak membatalkan dan menerima refund.
        return $user->id === $order->employer_id;
    }

    private function isParticipant(User $user, Order $order): bool
    {
        return $user->id === $order->worker_id || $user->id === $order->employer_id;
    }
}
