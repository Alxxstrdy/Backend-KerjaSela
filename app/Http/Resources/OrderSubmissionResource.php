<?php

namespace App\Http\Resources;

use App\Models\OrderSubmission;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OrderSubmission
 */
class OrderSubmissionResource extends JsonResource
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
            'note' => $this->note,
            'path' => $this->path,
            'mime' => $this->mime,
            'size' => $this->size !== null ? (int) $this->size : null,
            'revision_number' => (int) $this->revision_number,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
