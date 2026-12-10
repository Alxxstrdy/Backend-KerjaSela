<?php

namespace App\Http\Resources;

use App\Models\Profile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Profile
 */
class ProfileResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isOwner = $request->user()?->id === $this->user_id;

        return [
            'headline' => $this->headline,
            'bio' => $this->bio,
            'date_of_birth' => $this->when($isOwner, fn () => $this->date_of_birth?->toDateString()),
            'skills' => $this->skills ?? [],
            'rating' => [
                'average' => (float) $this->rating_avg,
                'count' => (int) $this->rating_count,
            ],
            'completed_jobs_count' => (int) $this->completed_jobs_count,
            'is_active' => (bool) $this->is_active,
            'company' => [
                'name' => $this->company_name,
                'description' => $this->company_description,
                'website' => $this->company_website,
                'logo_path' => $this->company_logo_path,
            ],
            'city' => $this->whenLoaded('city', fn ($city) => [
                'id' => $city->id,
                'name' => $city->name,
                'province' => $city->province,
            ]),
        ];
    }
}
