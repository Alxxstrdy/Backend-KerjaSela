<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\JobPost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MapController extends Controller
{
    /**
     * Titik task tayang untuk marker peta.
     *
     * Setiap task memakai koordinatnya sendiri. Task dengan koordinat yang
     * sama (dibulatkan 4 desimal, ~11 m) digabung jadi satu marker berisi
     * beberapa task. Filter lain sama dengan daftar task, tetapi filter kota
     * sengaja diabaikan agar semua marker tetap tampil.
     */
    public function jobs(Request $request): JsonResponse
    {
        $query = JobPost::query()
            ->published()
            ->whereNotNull('job_posts.latitude')
            ->whereNotNull('job_posts.longitude');

        $query->search($request->query('q'));

        if ($request->filled('category')) {
            $category = $request->query('category');

            $query->whereHas('category', function ($sub) use ($category): void {
                $sub->where('slug', $category)
                    ->orWhereHas('parent', fn ($parent) => $parent->where('slug', $category));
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

        $center = $this->center($request);
        $radius = $center ? min(max((float) $request->query('radius', 5), 1), 100) : null;

        $jobs = $query
            ->with('city:id,name,province,latitude,longitude')
            ->get([
                'job_posts.id',
                'job_posts.slug',
                'job_posts.title',
                'job_posts.city_id',
                'job_posts.latitude',
                'job_posts.longitude',
                'job_posts.budget_min',
                'job_posts.budget_max',
            ]);

        $groups = [];

        foreach ($jobs as $job) {
            $latitude = round((float) $job->latitude, 4);
            $longitude = round((float) $job->longitude, 4);
            $key = $latitude.'|'.$longitude;

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'location' => [
                        'latitude' => $latitude,
                        'longitude' => $longitude,
                    ],
                    'city' => [
                        'id' => (int) $job->city?->id,
                        'name' => $job->city?->name ?? 'Tanpa kota',
                        'province' => $job->city?->province ?? '',
                    ],
                    'jobs_count' => 0,
                    'job_ids' => [],
                    'title' => $job->title,
                    'budget_min' => (int) $job->budget_min,
                    'budget_max' => (int) $job->budget_max,
                    'distance_km' => null,
                ];
            }

            $groups[$key]['jobs_count']++;
            $groups[$key]['job_ids'][] = (int) $job->id;
            $groups[$key]['budget_min'] = min($groups[$key]['budget_min'], (int) $job->budget_min);
            $groups[$key]['budget_max'] = max($groups[$key]['budget_max'], (int) $job->budget_max);
        }

        $data = array_values($groups);

        if ($center && $radius !== null) {
            foreach ($data as $index => $item) {
                $data[$index]['distance_km'] = round($this->distanceKm(
                    $center['latitude'],
                    $center['longitude'],
                    $item['location']['latitude'],
                    $item['location']['longitude'],
                ), 1);
            }

            $data = array_values(array_filter(
                $data,
                fn (array $item): bool => $item['distance_km'] <= $radius,
            ));

            usort($data, fn (array $a, array $b): int => $a['distance_km'] <=> $b['distance_km']);
        } else {
            usort($data, function (array $a, array $b): int {
                return [$b['jobs_count'], $a['title']] <=> [$a['jobs_count'], $b['title']];
            });
        }

        return response()->json([
            'data' => $data,
            'meta' => [
                'total_jobs' => array_sum(array_column($data, 'jobs_count')),
                'total_points' => count($data),
                'total_cities' => count(array_unique(array_map(
                    fn (array $item): int => $item['city']['id'],
                    $data,
                ))),
                'generated_at' => now()->toIso8601String(),
                'center' => $center,
                'radius_km' => $radius,
            ],
        ]);
    }

    /**
     * Titik pusat pencarian dari query string, bila valid.
     *
     * @return array{latitude: float, longitude: float}|null
     */
    private function center(Request $request): ?array
    {
        if (! $request->filled('lat') || ! $request->filled('lng')) {
            return null;
        }

        $latitude = (float) $request->query('lat');
        $longitude = (float) $request->query('lng');

        if (abs($latitude) > 90 || abs($longitude) > 180) {
            return null;
        }

        return ['latitude' => $latitude, 'longitude' => $longitude];
    }

    /**
     * Jarak dua koordinat dalam kilometer (rumus Haversine).
     */
    private function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earth = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $earth * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
