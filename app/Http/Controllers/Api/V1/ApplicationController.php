<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\JobApplicationStatus;
use App\Enums\JobStatus;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreApplicationRequest;
use App\Http\Resources\JobApplicationResource;
use App\Models\JobApplication;
use App\Models\JobPost;
use App\Models\Notification;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Database\Eloquent\Builder;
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

        $missingProfile = $this->missingApplicationProfile($user);

        if ($missingProfile !== []) {
            return response()->json([
                'message' => 'Lengkapi profil wajib sebelum melamar: '.implode(', ', $missingProfile).'.',
                'missing_profile' => $missingProfile,
            ], 422);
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
     * Daftar lamaran yang dikirim oleh pekerja ("Saya Kerjakan").
     *
     * Mendukung pencarian pada judul/deskripsi task dan nama client, serta
     * filter tahap pekerjaan, kategori, budget, rentang waktu, dan urutan.
     * Tahap pekerjaan dipetakan dari status lamaran dan status order yang
     * benar-benar dipakai sistem (tidak ada status rekaan).
     */
    public function myApplications(Request $request): AnonymousResourceCollection
    {
        $query = JobApplication::where('worker_id', $request->user()->id)
            ->with(['job.category', 'job.city', 'job.employer.profile', 'order', 'order.latestPayment']);

        if ($request->filled('q')) {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $request->query('q')).'%';

            $query->where(function (Builder $outer) use ($like): void {
                $outer->whereHas('job', function (Builder $job) use ($like): void {
                    $job->where('title', 'like', $like)
                        ->orWhere('description', 'like', $like)
                        ->orWhere('address', 'like', $like)
                        ->orWhereHas('city', fn (Builder $city) => $city->where('name', 'like', $like));
                })->orWhereHas('job.employer', function (Builder $employer) use ($like): void {
                    $employer->where('name', 'like', $like)
                        ->orWhereHas('profile', fn (Builder $profile) => $profile->where('company_name', 'like', $like));
                });
            });
        }

        $this->applyApplicationStage($query, $request->query('stage'));

        if ($request->filled('category')) {
            $category = $request->query('category');

            $query->whereHas('job.category', function (Builder $sub) use ($category): void {
                $sub->where('slug', $category)
                    ->orWhereHas('parent', fn (Builder $parent) => $parent->where('slug', $category));
            });
        }

        if ($request->filled('budget_min')) {
            $query->whereHas('job', fn (Builder $job) => $job->where('budget_max', '>=', (int) $request->query('budget_min')));
        }

        if ($request->filled('budget_max')) {
            $query->whereHas('job', fn (Builder $job) => $job->where('budget_min', '<=', (int) $request->query('budget_max')));
        }

        $days = $this->periodDays($request->query('period'));

        if ($days !== null) {
            $query->where('applied_at', '>=', now()->subDays($days));
        }

        $budgetSub = JobPost::select('budget_max')->whereColumn('job_posts.id', 'job_applications.job_id');

        match ($request->query('sort', 'latest')) {
            'oldest' => $query->oldest('applied_at'),
            'budget_asc' => $query->orderBy(JobPost::select('budget_min')->whereColumn('job_posts.id', 'job_applications.job_id')),
            'budget_desc' => $query->orderByDesc($budgetSub),
            'deadline' => $query->orderBy(JobPost::select('deadline_at')->whereColumn('job_posts.id', 'job_applications.job_id')),
            default => $query->latest('applied_at'),
        };

        $applications = $query
            ->paginate(min(max((int) $request->query('per_page', 12), 1), 50))
            ->withQueryString();

        return JobApplicationResource::collection($applications);
    }

    /**
     * Petakan filter tahap ke status lamaran/order yang nyata.
     */
    private function applyApplicationStage(Builder $query, ?string $stage): void
    {
        if (blank($stage) || $stage === 'all') {
            return;
        }

        match ($stage) {
            'waiting' => $query->where(function (Builder $inner): void {
                $inner->where('status', JobApplicationStatus::Pending)
                    ->orWhereHas('order', fn (Builder $order) => $order->whereIn('status', [OrderStatus::Created, OrderStatus::Paid]));
            }),
            'working' => $query->whereHas('order', fn (Builder $order) => $order->where('status', OrderStatus::InProgress)),
            'review' => $query->whereHas('order', fn (Builder $order) => $order->where('status', OrderStatus::Submitted)),
            'done' => $query->whereHas('order', fn (Builder $order) => $order->where('status', OrderStatus::Completed)),
            'rejected' => $query->where('status', JobApplicationStatus::Rejected),
            'cancelled' => $query->where(function (Builder $inner): void {
                $inner->where('status', JobApplicationStatus::Withdrawn)
                    ->orWhereHas('order', fn (Builder $order) => $order->where('status', OrderStatus::Cancelled));
            }),
            default => null,
        };
    }

    /**
     * Ubah periode filter ("7d", "30d", "90d") menjadi jumlah hari.
     */
    private function periodDays(mixed $period): ?int
    {
        return match ($period) {
            '7d' => 7,
            '30d' => 30,
            '90d' => 90,
            default => null,
        };
    }

    /**
     * Daftar lamaran untuk sebuah task ("Request Masuk").
     */
    public function index(Request $request, JobPost $job): AnonymousResourceCollection
    {
        $this->authorize('viewApplications', $job);

        $applications = JobApplication::where('job_id', $job->id)
            ->with(['worker.profile'])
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

    /**
     * Syarat wajib melamar. Pengalaman dan portofolio sengaja tidak termasuk
     * agar pengguna baru tetap bisa melamar.
     *
     * @return array<int, string>
     */
    private function missingApplicationProfile(User $user): array
    {
        $user->loadMissing('profile');
        $missing = [];

        if (blank(trim((string) $user->name))) {
            $missing[] = 'Nama lengkap';
        }
        if (blank($user->avatar_path)) {
            $missing[] = 'Foto profil';
        }
        if (blank(trim((string) $user->phone))) {
            $missing[] = 'Nomor HP';
        }
        if (! $user->profile?->city_id) {
            $missing[] = 'Lokasi domisili';
        }

        return $missing;
    }
}
