<?php

namespace App\Http\Resources;

use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Payment
 */
class PaymentResource extends JsonResource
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
            'order_id' => $this->order_id,
            'gateway' => $this->gateway->value,
            'reference' => $this->gateway_reference,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'method' => $this->method,
            'amount' => (int) $this->amount,
            'fee' => $this->fee !== null ? (int) $this->fee : null,
            'redirect_url' => $this->redirectUrl(),
            'snap_token' => $this->payload['token'] ?? null,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
