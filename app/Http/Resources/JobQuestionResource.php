<?php

namespace App\Http\Resources;

use App\Models\JobQuestion;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin JobQuestion
 */
class JobQuestionResource extends JsonResource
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
            'job_id' => $this->job_post_id,
            'question' => $this->question,
            'answer' => $this->answer,
            'is_answered' => $this->is_answered,
            'answered_at' => $this->answered_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            // Pertanyaan bisa dibaca publik, jadi gunakan profil aman.
            'asker' => $this->whenLoaded('asker', fn (User $asker) => new PublicUserResource($asker)),
        ];
    }
}
