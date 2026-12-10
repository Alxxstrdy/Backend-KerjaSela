<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RequestOrderRevisionRequest;
use App\Http\Requests\Api\V1\SubmitOrderRequest;
use App\Http\Resources\OrderResource;
use App\Http\Resources\OrderSubmissionResource;
use App\Http\Resources\PaymentResource;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\RefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function __construct(
        private readonly OrderService $orderService,
        private readonly PaymentService $paymentService,
        private readonly RefundService $refundService,
    ) {}

    /**
     * "History Task": daftar order otomatis mengikuti sisi yang sedang login.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        $query = Order::query()
            ->where(function ($sub) use ($user): void {
                $sub->where('worker_id', $user->id)
                    ->orWhere('employer_id', $user->id);
            })
            ->with(['job.category', 'job.city', 'worker', 'employer', 'latestPayment'])
            ->latest();

        if ($request->filled('status')) {
            $statuses = array_filter(explode(',', (string) $request->query('status')));

            $query->whereIn('status', $statuses);
        }

        $orders = $query->paginate(min(max((int) $request->query('per_page', 12), 1), 50))
            ->withQueryString();

        return OrderResource::collection($orders);
    }

    /**
     * Detail order beserta riwayat status dan bukti hasil kerja.
     */
    public function show(Request $request, Order $order): JsonResponse
    {
        $this->authorize('view', $order);

        $order->load(['job.category', 'job.city', 'worker', 'employer', 'latestPayment', 'submissions', 'statusHistories.actor']);

        return response()->json([
            'data' => array_merge(
                (new OrderResource($order))->toArray($request),
                ['available_actions' => $this->orderService->allowedActions($order, $request->user())],
            ),
        ]);
    }

    /**
     * Pekerja mulai mengerjakan order.
     */
    public function start(Request $request, Order $order): JsonResponse
    {
        $this->authorize('start', $order);

        $order = $this->orderService->transition($order, OrderStatus::InProgress, $request->user());

        return response()->json([
            'message' => 'Pekerjaan dimulai.',
            'data' => (new OrderResource($order->load(['job', 'worker', 'employer', 'latestPayment'])))->toArray($request),
        ]);
    }

    /**
     * Pemberi kerja meminta revisi dengan catatan wajib.
     *
     * Status kembali ke in_progress melalui transisi Submitted -> InProgress
     * yang sama dengan alur lama, tetapi memakai aksi dan endpoint eksplisit
     * sehingga pekerja tidak pernah melihat tombol "Mulai kerjakan".
     */
    public function requestRevision(RequestOrderRevisionRequest $request, Order $order): JsonResponse
    {
        $this->authorize('requestRevision', $order);

        $order = $this->orderService->transition(
            $order,
            OrderStatus::InProgress,
            $request->user(),
            $request->validated('note'),
        );

        return response()->json([
            'message' => 'Permintaan revisi dikirim ke pekerja.',
            'data' => (new OrderResource($order->load(['job', 'worker', 'employer', 'latestPayment', 'statusHistories.actor'])))->toArray($request),
        ]);
    }

    /**
     * Simulasi pembayaran oleh pemberi kerja (hanya non-production).
     */
    public function paySimulated(Request $request, Order $order): JsonResponse
    {
        abort_unless(config('payment.simulation_enabled'), 403, 'Simulation disabled.');
        $this->authorize('pay', $order);

        $this->paymentService->simulatePayment($order);

        $order = $order->fresh()->load(['job', 'worker', 'employer', 'latestPayment']);

        return response()->json([
            'message' => 'Pembayaran disimulasikan (mode lokal).',
            'data' => (new OrderResource($order))->toArray($request),
        ]);
    }

    /**
     * Pembayaran via Midtrans Snap.
     */
    public function pay(Request $request, Order $order): JsonResponse
    {
        $this->authorize('pay', $order);

        abort_unless(
            (bool) config('payment.simulation'),
            403,
            'Pembayaran langsung dinonaktifkan. Gunakan endpoint pembayaran Midtrans.',
        );

        if (! config('payment.simulation_enabled')) {
            abort(403, 'Pembayaran langsung dinonaktifkan. Gunakan endpoint pembayaran Midtrans.');
        }

        $this->paymentService->simulatePayment($order);

        $order = $order->fresh()->load(['job', 'worker', 'employer', 'latestPayment']);

        return response()->json([
            'message' => 'Pembayaran disimulasikan (mode lokal).',
            'data' => (new OrderResource($order))->toArray($request),
        ]);
    }

    /**
     * Pekerja mengirim bukti hasil kerja.
     */
    public function submit(SubmitOrderRequest $request, Order $order): JsonResponse
    {
        $this->authorize('submit', $order);

        [$submission, $order] = DB::transaction(function () use ($order, $request): array {
            $submission = $this->orderService->submit(
                $order,
                $request->user(),
                $request->file('file'),
                $request->validated('note'),
            );

            $updated = $this->orderService->transition($order, OrderStatus::Submitted, $request->user());

            return [$submission, $updated];
        });

        return response()->json([
            'message' => 'Bukti hasil berhasil dikirim.',
            'data' => (new OrderResource($order->load(['job', 'worker', 'employer', 'latestPayment', 'submissions', 'statusHistories'])))->toArray($request),
            'submission' => (new OrderSubmissionResource($submission))->toArray($request),
        ], 201);
    }

    /**
     * Daftar bukti hasil kerja pada sebuah order.
     */
    public function submissions(Request $request, Order $order): AnonymousResourceCollection
    {
        $this->authorize('view', $order);

        $submissions = $order->submissions()->get();

        return OrderSubmissionResource::collection($submissions);
    }

    /**
     * Pemberi kerja menyetujui hasil kerja sehingga order selesai.
     */
    public function approve(Request $request, Order $order): JsonResponse
    {
        $this->authorize('approve', $order);

        $order = $this->orderService->transition($order, OrderStatus::Completed, $request->user());

        return response()->json([
            'message' => 'Hasil kerja disetujui, task selesai.',
            'data' => (new OrderResource($order->load(['job', 'worker', 'employer', 'latestPayment'])))->toArray($request),
        ]);
    }

    /**
     * Batalkan order.
     */
    public function cancel(Request $request, Order $order): JsonResponse
    {
        $this->authorize('cancel', $order);

        $reason = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ])['reason'] ?? null;

        $result = $this->refundService->cancelBeforeWork($order, $request->user(), $reason);

        $data = (new OrderResource(
            $result['order']->load(['job', 'worker', 'employer', 'latestPayment']),
        ))->toArray($request);

        if ($result['payment'] !== null) {
            $data['payment'] = (new PaymentResource($result['payment']))->toArray($request);
        }

        return response()->json([
            'message' => $result['message'],
            'data' => $data,
        ]);
    }
}
