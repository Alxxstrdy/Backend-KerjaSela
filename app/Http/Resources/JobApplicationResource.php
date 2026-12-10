<?php

namespace App\Http\Resources;

use App\Models\JobApplication;
use App\Models\JobPost;
use App\Models\Order;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin JobApplication
 */
class JobApplicationResource extends JsonResource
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
            'job_id' => $this->job_id,
            'message' => $this->message,
            'offered_price' => $this->offered_price !== null ? (int) $this->offered_price : null,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'applied_at' => $this->applied_at?->toIso8601String(),
            'responded_at' => $this->responded_at?->toIso8601String(),
            // Daftar pelamar dibaca pemberi kerja; kontak penuh baru tersedia
            // di order setelah lamaran diterima.
            'worker' => $this->whenLoaded('worker', fn (User $worker) => new PublicUserResource($worker)),
            'job' => $this->whenLoaded('job', fn (JobPost $job) => new JobPostResource($job)),
            'order' => $this->whenLoaded('order', fn (Order $order) => new OrderResource($order)),
        ];
    }
}
