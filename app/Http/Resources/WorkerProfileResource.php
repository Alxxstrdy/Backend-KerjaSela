<?php

namespace App\Http\Resources;

use App\Models\City;
use App\Models\WorkerProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WorkerProfile
 */
class WorkerProfileResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'headline' => $this->headline,
            'bio' => $this->bio,
            'skills' => $this->skills ?? [],
            'rating' => [
                'average' => (float) $this->rating_avg,
                'count' => (int) $this->rating_count,
            ],
            'completed_jobs_count' => (int) $this->completed_jobs_count,
            'is_active' => (bool) $this->is_active,
            'city' => $this->whenLoaded('city', fn (City $city) => new CityResource($city)),
        ];
    }
}
