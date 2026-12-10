<?php

namespace App\Http\Resources;

use App\Models\Payment;
use App\Services\FeeService;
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
            'breakdown' => app(FeeService::class)->snapshotForPayment($this->resource),
            'refund' => $this->refundSummary(),
            'redirect_url' => $this->redirectUrl(),
            'snap_token' => $this->payload['token'] ?? null,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * Ringkasan refund dari snapshot payload. Tidak pernah dihitung ulang.
     *
     * @return array<string, mixed>|null
     */
    private function refundSummary(): ?array
    {
        $refund = $this->payload['refund'] ?? null;

        if (! is_array($refund)) {
            return null;
        }

        $status = (string) ($refund['status'] ?? 'pending');

        return [
            'refund_key' => isset($refund['refund_key']) ? (string) $refund['refund_key'] : null,
            'amount' => isset($refund['amount']) ? (int) $refund['amount'] : (int) $this->amount,
            'status' => $status,
            'status_label' => $status === 'confirmed' ? 'Dikonfirmasi' : 'Menunggu konfirmasi gateway',
            'attempts' => isset($refund['attempts']) ? (int) $refund['attempts'] : null,
            'reference' => isset($refund['gateway_reference']) ? (string) $refund['gateway_reference'] : null,
            'last_error' => isset($refund['last_error']) ? (string) $refund['last_error'] : null,
            'requested_at' => isset($refund['in_flight_at']) ? (string) $refund['in_flight_at'] : null,
            'confirmed_at' => isset($refund['confirmed_at']) ? (string) $refund['confirmed_at'] : null,
        ];
    }
}
