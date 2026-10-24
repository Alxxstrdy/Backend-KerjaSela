<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\PaymentException;
use App\Http\Controllers\Controller;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MidtransWebhookController extends Controller
{
    /**
     * Notifikasi pembayaran dari Midtrans.
     *
     * Tidak memakai auth:sanctum karena dipanggil server Midtrans. Keaslian
     * request dijaga oleh signature_key (SHA512) yang dihitung ulang di sini.
     */
    public function __invoke(Request $request, PaymentService $paymentService): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->json()->all() ?: $request->all();

        if (! $paymentService->verifySignature($payload)) {
            throw new PaymentException('Signature notifikasi Midtrans tidak valid.', 403);
        }

        $payment = $paymentService->handleNotification($payload);

        return response()->json([
            'message' => 'Notifikasi pembayaran diproses.',
            'data' => [
                'order_id' => $payment->order_id,
                'payment_status' => $payment->status->value,
            ],
        ]);
    }
}
