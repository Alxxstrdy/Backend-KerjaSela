<?php

namespace App\Services;

use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;

class WalletService
{
    public function getOrCreateWallet(int $userId): Wallet
    {
        return Wallet::firstOrCreate(
            ['user_id' => $userId],
            ['balance' => 0, 'hold_balance' => 0, 'status' => 'active'],
        );
    }

    public function hasOrderCredit(int $orderId): bool
    {
        return WalletTransaction::where('reference_type', 'order')
            ->where('reference_id', $orderId)
            ->where('type', 'credit')
            ->exists();
    }

    public function creditForOrder(int $userId, int $orderId, int $amount, string $description, array $meta = []): WalletTransaction
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Amount must be greater than 0');
        }

        return DB::transaction(function () use ($userId, $orderId, $amount, $description, $meta): WalletTransaction {
            $wallet = Wallet::where('user_id', $userId)->lockForUpdate()->first();

            if (! $wallet) {
                $wallet = Wallet::create([
                    'user_id' => $userId,
                    'balance' => 0,
                    'hold_balance' => 0,
                    'status' => 'active',
                ]);
                $wallet = Wallet::whereKey($wallet->id)->lockForUpdate()->first();
            }

            if ($this->hasOrderCredit($orderId)) {
                throw new \Exception('Order already credited to wallet');
            }

            $wallet->balance += $amount;
            $wallet->save();

            $transaction = WalletTransaction::create([
                'wallet_id' => $wallet->id,
                'user_id' => $userId,
                'type' => 'credit',
                'direction' => 'in',
                'amount' => $amount,
                'balance_after' => $wallet->balance,
                'reference_type' => 'order',
                'reference_id' => $orderId,
                'description' => $description,
                'meta' => $meta,
            ]);

            return $transaction;
        });
    }
}
