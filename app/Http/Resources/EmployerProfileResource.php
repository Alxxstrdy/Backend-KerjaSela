<?php

namespace App\Http\Resources;

use App\Models\City;
use App\Models\EmployerProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployerProfile
 */
class EmployerProfileResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'company_name' => $this->company_name,
            'description' => $this->description,
            'logo_path' => $this->logo_path,
            'website' => $this->website,
            'rating' => [
                'average' => (float) $this->rating_avg,
                'count' => (int) $this->rating_count,
            ],
            'is_active' => (bool) $this->is_active,
            'city' => $this->whenLoaded('city', fn (City $city) => new CityResource($city)),
        ];
    }
}
