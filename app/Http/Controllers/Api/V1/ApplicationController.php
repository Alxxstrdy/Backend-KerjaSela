<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\JobApplicationStatus;
use App\Enums\JobStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreApplicationRequest;
use App\Http\Resources\JobApplicationResource;
use App\Models\JobApplication;
use App\Models\JobPost;
use App\Models\Notification;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class ApplicationController extends Controller
{
    public function __construct(private readonly OrderService $orderService) {}

    /**
     * Kirim lamaran untuk sebuah task ("Request Task").
     */
    public function store(StoreApplicationRequest $request, JobPost $job): JsonResponse
    {
        $user = $request->user();

        if ($job->employer_id === $user->id) {
            return response()->json(['message' => 'Kamu tidak bisa melamar task milikmu sendiri.'], 422);
        }

        if ($job->status !== JobStatus::Published) {
            return response()->json(['message' => 'Task ini sudah tidak menerima lamaran.'], 422);
        }

        if (! $job->is_spot_available) {
            return response()->json(['message' => 'Kuota task sudah penuh.'], 422);
        }

        $existing = JobApplication::where('job_id', $job->id)
            ->where('worker_id', $user->id)
            ->first();

        if ($existing) {
            return response()->json(['message' => 'Kamu sudah melamar task ini sebelumnya.'], 422);
        }

        $data = $request->validated();

        $application = JobApplication::create([
            'job_id' => $job->id,
            'worker_id' => $user->id,
            'message' => $data['message'] ?? null,
            'offered_price' => $data['offered_price'] ?? null,
            'status' => JobApplicationStatus::Pending,
            'applied_at' => now(),
        ]);

        Notification::create([
            'user_id' => $job->employer_id,
            'type' => 'application',
            'title' => 'Lamaran baru masuk',
            'body' => 'Ada lamaran baru untuk task "'.$job->title.'".',
            'data' => ['application_id' => $application->id, 'job_id' => $job->id],
        ]);

        return response()->json([
            'message' => 'Lamaran berhasil dikirim.',
            'data' => (new JobApplicationResource($application->load('worker')))->toArray($request),
        ], 201);
    }

    /**
     * Daftar lamaran yang dikirim oleh pekerja ("Request Saya").
     */
    public function myApplications(Request $request): AnonymousResourceCollection
    {
        $applications = JobApplication::where('worker_id', $request->user()->id)
            ->with(['job.category', 'job.city', 'job.employer.employerProfile'])
            ->latest('applied_at')
            ->paginate(min(max((int) $request->query('per_page', 12), 1), 50))
            ->withQueryString();

        return JobApplicationResource::collection($applications);
    }

    /**
     * Daftar lamaran untuk sebuah task ("Request Masuk").
     */
    public function index(Request $request, JobPost $job): AnonymousResourceCollection
    {
        $this->authorize('viewApplications', $job);

        $applications = JobApplication::where('job_id', $job->id)
            ->with(['worker.workerProfile'])
            ->latest('applied_at')
            ->paginate(min(max((int) $request->query('per_page', 12), 1), 50))
            ->withQueryString();

        return JobApplicationResource::collection($applications);
    }

    /**
     * Terima lamaran: buat order dan kunci satu spot pada task.
     */
    public function accept(Request $request, JobApplication $application): JsonResponse
    {
        $this->authorize('accept', $application);

        if ($application->status !== JobApplicationStatus::Pending) {
            return response()->json(['message' => 'Lamaran ini sudah diproses.'], 422);
        }

        $order = $this->orderService->createFromApplication($application);

        return response()->json([
            'message' => 'Lamaran diterima, order dibuat.',
            'data' => (new JobApplicationResource($application->fresh()->load('worker')))->toArray($request),
            'order_id' => $order->id,
        ], 201);
    }

    /**
     * Tolak lamaran.
     */
    public function reject(Request $request, JobApplication $application): JsonResponse
    {
        $this->authorize('reject', $application);

        if ($application->status !== JobApplicationStatus::Pending) {
            return response()->json(['message' => 'Lamaran ini sudah diproses.'], 422);
        }

        DB::transaction(function () use ($application): void {
            $application->update([
                'status' => JobApplicationStatus::Rejected,
                'responded_at' => now(),
            ]);
        });

        Notification::create([
            'user_id' => $application->worker_id,
            'type' => 'application',
            'title' => 'Lamaran ditolak',
            'body' => 'Lamaranmu untuk task "'.$application->job->title.'" belum diterima.',
            'data' => ['application_id' => $application->id, 'job_id' => $application->job_id],
        ]);

        return response()->json([
            'message' => 'Lamaran ditolak.',
            'data' => (new JobApplicationResource($application->fresh()->load('worker')))->toArray($request),
        ]);
    }
}
