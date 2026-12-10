<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\JobStatus;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreJobRequest;
use App\Http\Requests\Api\V1\UpdateJobRequest;
use App\Http\Resources\JobPostResource;
use App\Models\JobPost;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Str;

class JobController extends Controller
{
    /**
     * Daftar task yang tayang dengan filter dan pagination.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = JobPost::published()
            ->with(['category', 'city', 'employer.profile'])
            ->withCount('applications');

        $query->search($request->query('q'));

        if ($request->filled('category')) {
            $category = $request->query('category');

            $query->whereHas('category', function ($sub) use ($category): void {
                $sub->where('slug', $category)
                    ->orWhereHas('parent', fn ($parent) => $parent->where('slug', $category));
            });
        }

        if ($request->filled('city')) {
            $city = $request->query('city');

            $query->whereHas('city', function ($sub) use ($city): void {
                $sub->where('id', $city)->orWhere('name', $city);
            });
        }

        if ($request->filled('ids')) {
            $ids = collect(explode(',', (string) $request->query('ids')))
                ->map(fn ($id) => (int) trim($id))
                ->filter()
                ->unique()
                ->take(50)
                ->values();

            if ($ids->isNotEmpty()) {
                $query->whereIn('job_posts.id', $ids);
            }
        }

        if ($request->filled('mode')) {
            $query->where('work_mode', $request->query('mode'));
        }

        if ($request->filled('budget_min')) {
            $query->where('budget_max', '>=', (int) $request->query('budget_min'));
        }

        if ($request->filled('budget_max')) {
            $query->where('budget_min', '<=', (int) $request->query('budget_max'));
        }

        $near = $this->nearFilter($request);

        if ($near) {
            $query->near($near['latitude'], $near['longitude'], $near['radius']);
        }

        match ($request->query('sort', 'latest')) {
            'budget_asc' => $query->orderBy('budget_min'),
            'budget_desc' => $query->orderByDesc('budget_max'),
            'deadline' => $query->orderBy('deadline_at'),
            'popular' => $query->orderByDesc('views_count'),
            default => $query->latest('published_at'),
        };

        $perPage = min(max((int) $request->query('per_page', 12), 1), 50);

        $jobs = $query->paginate($perPage)->withQueryString();

        return JobPostResource::collection($jobs);
    }

    /**
     * Detail satu task.
     */
    public function show(Request $request, string $slug): JsonResponse
    {
        $job = JobPost::published()
            // Slug dan ID numerik sama-sama tunduk pada filter published,
            // sehingga /jobs/123 tidak membocorkan draf atau task ditutup.
            ->where(function ($query) use ($slug) {
                $query->where('slug', $slug);

                if (ctype_digit($slug)) {
                    $query->orWhere('id', (int) $slug);
                }
            })
            ->with(['category', 'city', 'employer.profile'])
            ->firstOrFail();

        $job->increment('views_count');

        return response()->json([
            'data' => (new JobPostResource($job->refresh()))->toArray($request),
        ]);
    }

    /**
     * Buat task baru sebagai pemberi kerja.
     */
    public function store(StoreJobRequest $request): JsonResponse
    {
        $this->authorize('create', JobPost::class);

        $user = $request->user();

        $missingProfile = $this->missingJobCreatorProfile($user);

        if ($missingProfile !== []) {
            return response()->json([
                'message' => 'Lengkapi profil wajib sebelum memasang task: '.implode(', ', $missingProfile).'.',
                'missing_profile' => $missingProfile,
            ], 422);
        }

        $data = $request->validated();
        $publish = (bool) ($data['publish'] ?? false);

        $job = JobPost::create([
            'employer_id' => $request->user()->id,
            'title' => $data['title'],
            'slug' => $this->uniqueSlug($data['title']),
            'description' => $data['description'],
            'category_id' => $data['category_id'],
            'work_mode' => $data['work_mode'],
            'city_id' => $data['city_id'] ?? null,
            'address' => $data['address'] ?? null,
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'budget_min' => $data['budget_min'],
            'budget_max' => $data['budget_max'],
            'budget_type' => $data['budget_type'],
            'deadline_at' => $data['deadline_at'] ?? null,
            'spots_total' => $data['spots_total'] ?? 1,
            'spots_filled' => 0,
            'status' => $publish ? JobStatus::Published : JobStatus::Draft,
            'requirements' => $data['requirements'] ?? [],
            'published_at' => $publish ? now() : null,
        ]);

        $job->load(['category', 'city']);

        return response()->json([
            'message' => 'Task berhasil dibuat.',
            'data' => (new JobPostResource($job))->toArray($request),
        ], 201);
    }

    /**
     * Daftar task milik pemberi kerja yang sedang login ("Saya Berikan").
     *
     * Mendukung pencarian judul/deskripsi/kota dan nama tasker, filter tahap
     * (draf, tayang, order berjalan, selesai, ditutup), kategori, budget,
     * rentang waktu, dan urutan.
     */
    public function myJobs(Request $request): AnonymousResourceCollection
    {
        $query = JobPost::where('employer_id', $request->user()->id)
            ->with(['category', 'city', 'latestOrder.worker.profile', 'latestOrder.latestPayment'])
            ->withCount('applications');

        if ($request->filled('q')) {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $request->query('q')).'%';

            $query->where(function (Builder $outer) use ($like): void {
                $outer->where('title', 'like', $like)
                    ->orWhere('description', 'like', $like)
                    ->orWhere('address', 'like', $like)
                    ->orWhereHas('city', fn (Builder $city) => $city->where('name', 'like', $like))
                    ->orWhereHas('orders.worker', fn (Builder $worker) => $worker->where('name', 'like', $like));
            });
        }

        $this->applyJobStage($query, $request->query('stage'));

        if ($request->filled('category')) {
            $category = $request->query('category');

            $query->whereHas('category', function (Builder $sub) use ($category): void {
                $sub->where('slug', $category)
                    ->orWhereHas('parent', fn (Builder $parent) => $parent->where('slug', $category));
            });
        }

        if ($request->filled('budget_min')) {
            $query->where('budget_max', '>=', (int) $request->query('budget_min'));
        }

        if ($request->filled('budget_max')) {
            $query->where('budget_min', '<=', (int) $request->query('budget_max'));
        }

        $days = $this->periodDays($request->query('period'));

        if ($days !== null) {
            $query->where('created_at', '>=', now()->subDays($days));
        }

        match ($request->query('sort', 'latest')) {
            'oldest' => $query->oldest('created_at'),
            'budget_asc' => $query->orderBy('budget_min'),
            'budget_desc' => $query->orderByDesc('budget_max'),
            'deadline' => $query->orderBy('deadline_at'),
            default => $query->latest('created_at'),
        };

        $jobs = $query
            ->paginate(min(max((int) $request->query('per_page', 12), 1), 50))
            ->withQueryString();

        return JobPostResource::collection($jobs);
    }

    /**
     * Petakan filter tahap ke status task dan order yang nyata.
     */
    private function applyJobStage(Builder $query, ?string $stage): void
    {
        if (blank($stage) || $stage === 'all') {
            return;
        }

        match ($stage) {
            'draft' => $query->where('status', JobStatus::Draft),
            'open' => $query->where('status', JobStatus::Published)->whereDoesntHave('orders'),
            'waiting' => $query->whereHas('latestOrder', fn (Builder $order) => $order->whereIn('status', [OrderStatus::Created, OrderStatus::Paid])),
            'working' => $query->whereHas('latestOrder', fn (Builder $order) => $order->where('status', OrderStatus::InProgress)),
            'review' => $query->whereHas('latestOrder', fn (Builder $order) => $order->where('status', OrderStatus::Submitted)),
            'done' => $query->whereHas('latestOrder', fn (Builder $order) => $order->where('status', OrderStatus::Completed)),
            'cancelled' => $query->whereHas('latestOrder', fn (Builder $order) => $order->where('status', OrderStatus::Cancelled)),
            'closed' => $query->where('status', JobStatus::Closed)->whereDoesntHave('latestOrder'),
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
     * Ubah task milik sendiri.
     */
    public function update(UpdateJobRequest $request, JobPost $job): JsonResponse
    {
        $this->authorize('update', $job);

        $data = $request->validated();

        if (isset($data['title'])) {
            $job->title = $data['title'];
            $job->slug = $this->uniqueSlug($data['title'], $job->id);
        }

        $job->fill($this->onlyKeys($data, [
            'description',
            'category_id',
            'work_mode',
            'city_id',
            'address',
            'latitude',
            'longitude',
            'budget_min',
            'budget_max',
            'budget_type',
            'deadline_at',
            'spots_total',
            'requirements',
        ]));

        $job->save();
        $job->load(['category', 'city']);

        return response()->json([
            'message' => 'Task berhasil diperbarui.',
            'data' => (new JobPostResource($job))->toArray($request),
        ]);
    }

    /**
     * Hapus task milik sendiri (soft delete).
     */
    public function destroy(Request $request, JobPost $job): JsonResponse
    {
        $this->authorize('delete', $job);

        $job->delete();

        return response()->json(['message' => 'Task berhasil dihapus.']);
    }

    /**
     * Tayangkan task yang sebelumnya berstatus draf.
     */
    public function publish(Request $request, JobPost $job): JsonResponse
    {
        $this->authorize('publish', $job);

        if ($job->status === JobStatus::Published) {
            return response()->json(['message' => 'Task sudah tayang.']);
        }

        $job->update([
            'status' => JobStatus::Published,
            'published_at' => now(),
        ]);

        return response()->json([
            'message' => 'Task berhasil ditayangkan.',
            'data' => (new JobPostResource($job->load(['category', 'city'])))->toArray($request),
        ]);
    }

    /**
     * Normalisasi filter "dekat saya" (lat, lng, radius km) dari query string.
     *
     * @return array{latitude: float, longitude: float, radius: float}|null
     */
    private function nearFilter(Request $request): ?array
    {
        if (! $request->filled('lat') || ! $request->filled('lng')) {
            return null;
        }

        $latitude = (float) $request->query('lat');
        $longitude = (float) $request->query('lng');

        if (abs($latitude) > 90 || abs($longitude) > 180) {
            return null;
        }

        $radius = (float) $request->query('radius', 5);
        $radius = min(max($radius, 1), 100);

        return [
            'latitude' => $latitude,
            'longitude' => $longitude,
            'radius' => $radius,
        ];
    }

    /**
     * Buat slug unik dari judul task.
     */
    private function uniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $base = Str::slug($title) ?: 'task';

        do {
            $slug = $base.'-'.Str::lower(Str::random(6));
        } while (JobPost::where('slug', $slug)
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists());

        return $slug;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $keys
     * @return array<string, mixed>
     */
    private function onlyKeys(array $data, array $keys): array
    {
        return array_intersect_key($data, array_flip($keys));
    }

    private function missingJobCreatorProfile(User $user): array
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
