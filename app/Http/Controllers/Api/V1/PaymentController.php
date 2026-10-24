<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\Order;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    public function __construct(private readonly PaymentService $paymentService) {}

    /**
     * Buat (atau pakai ulang) transaksi pembayaran Midtrans untuk sebuah order.
     */
    public function store(Request $request, Order $order): JsonResponse
    {
        $this->authorize('pay', $order);

        $payment = $this->paymentService->createForOrder($order);

        return response()->json([
            'message' => 'Transaksi pembayaran siap.',
            'data' => (new PaymentResource($payment))->toArray($request),
        ], 201);
    }

    /**
     * Status pembayaran terakhir. Dipakai frontend untuk polling selama
     * webhook belum bisa menjangkau server lokal.
     */
    public function show(Request $request, Order $order): JsonResponse
    {
        $this->authorize('view', $order);

        $payment = $this->paymentService->latestForOrder($order);

        if ($payment === null) {
            return response()->json(['data' => null]);
        }

        $payment = $this->paymentService->syncStatus($payment);

        return response()->json([
            'data' => (new PaymentResource($payment))->toArray($request),
        ]);
    }
}
