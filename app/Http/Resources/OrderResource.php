<?php

namespace App\Http\Resources;

use App\Models\JobPost;
use App\Models\Order;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Order
 */
class OrderResource extends JsonResource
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
            'application_id' => $this->application_id,
            'agreed_price' => (int) $this->agreed_price,
            'platform_fee' => (int) $this->platform_fee,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'due_at' => $this->due_at?->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'job' => $this->whenLoaded('job', fn (JobPost $job) => new JobPostResource($job)),
            'worker' => $this->whenLoaded('worker', fn (User $worker) => new UserResource($worker)),
            'employer' => $this->whenLoaded('employer', fn (User $employer) => new UserResource($employer)),
            'submissions' => $this->whenLoaded('submissions', fn ($submissions) => OrderSubmissionResource::collection($submissions)),
            'status_histories' => $this->whenLoaded('statusHistories', fn ($histories) => OrderStatusHistoryResource::collection($histories)),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
