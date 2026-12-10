<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WalletController extends Controller
{
    public function __construct(protected WalletService $walletService) {}

    /**
     * Ringkasan saldo milik pengguna yang sedang masuk.
     *
     * Endpoint ini hanya membaca data. Aturan kapan dana menjadi tersedia,
     * withdrawal, dan payout sengaja tidak diubah di sini.
     */
    public function show(Request $request): JsonResponse
    {
        $wallet = $this->walletService->getOrCreateWallet($request->user()->id);

        $transactions = $wallet->transactions()
            ->latest()
            ->limit(20)
            ->get()
            ->map(fn ($transaction) => [
                'id' => $transaction->id,
                'type' => $transaction->type,
                'direction' => $transaction->direction,
                'amount' => $transaction->amount,
                'balance_after' => $transaction->balance_after,
                'reference_type' => $transaction->reference_type,
                'reference_id' => $transaction->reference_id,
                'description' => $transaction->description,
                'created_at' => $transaction->created_at?->toISOString(),
            ]);

        return response()->json([
            'data' => [
                'available_balance' => $wallet->balance,
                'pending_balance' => $wallet->hold_balance,
                'status' => $wallet->status,
                'transactions' => $transactions,
            ],
        ]);
    }
}
