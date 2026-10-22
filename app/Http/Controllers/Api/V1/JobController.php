<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\JobStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreJobRequest;
use App\Http\Requests\Api\V1\UpdateJobRequest;
use App\Http\Resources\JobPostResource;
use App\Models\JobPost;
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
            ->with(['category', 'city', 'employer.employerProfile'])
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

        if ($request->filled('mode')) {
            $query->where('work_mode', $request->query('mode'));
        }

        if ($request->filled('budget_min')) {
            $query->where('budget_max', '>=', (int) $request->query('budget_min'));
        }

        if ($request->filled('budget_max')) {
            $query->where('budget_min', '<=', (int) $request->query('budget_max'));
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
            ->where('slug', $slug)
            ->when(ctype_digit($slug), fn ($query) => $query->orWhere('id', (int) $slug))
            ->with(['category', 'city', 'employer.employerProfile'])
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
     * Daftar task milik pemberi kerja yang sedang login.
     */
    public function myJobs(Request $request): AnonymousResourceCollection
    {
        $jobs = JobPost::where('employer_id', $request->user()->id)
            ->with(['category', 'city'])
            ->withCount('applications')
            ->latest()
            ->paginate(min(max((int) $request->query('per_page', 12), 1), 50))
            ->withQueryString();

        return JobPostResource::collection($jobs);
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
}
