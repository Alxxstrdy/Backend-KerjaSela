<?php

namespace App\Http\Resources;

use App\Models\Category;
use App\Models\City;
use App\Models\JobPost;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin JobPost
 */
class JobPostResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'description' => $this->description,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'work_mode' => $this->work_mode->value,
            'work_mode_label' => $this->work_mode->label(),
            'budget' => [
                'min' => (int) $this->budget_min,
                'max' => (int) $this->budget_max,
                'type' => $this->budget_type->value,
                'type_label' => $this->budget_type->label(),
            ],
            'spots' => [
                'total' => (int) $this->spots_total,
                'filled' => (int) $this->spots_filled,
                'available' => $this->is_spot_available,
            ],
            'requirements' => $this->requirements ?? [],
            'address' => $this->address,
            'deadline_at' => $this->deadline_at?->toIso8601String(),
            'published_at' => $this->published_at?->toIso8601String(),
            'views_count' => (int) $this->views_count,
            'category' => $this->whenLoaded('category', fn (Category $category) => new CategoryResource($category)),
            'city' => $this->whenLoaded('city', fn (City $city) => new CityResource($city)),
            'employer' => $this->whenLoaded('employer', fn (User $employer) => new UserResource($employer)),
            'applications_count' => $this->whenCounted('applications'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
