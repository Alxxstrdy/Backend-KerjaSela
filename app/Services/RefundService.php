<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Exceptions\PaymentException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\User;
use App\Services\Payments\PaymentGatewayContract;
use App\Services\Payments\RefundProof;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Refund penuh untuk pembatalan sebelum Tasker mulai bekerja.
 *
 * Gateway dipanggil DI LUAR database transaction. Preflight penuh dilakukan
 * di fase klaim; lock hanya diambil pada fase klaim dan konfirmasi/gagal.
 */
class RefundService
{
    private const IN_FLIGHT_TTL_MINUTES = 10;

    public function __construct(
        private readonly PaymentGatewayContract $gateway,
        private readonly OrderService $orderService,
    ) {}

    /**
     * @return array{kind: string, order: Order, payment: ?Payment, message: string, refunded: bool}
     */
    public function cancelBeforeWork(Order $order, User $actor, ?string $reason): array
    {
        $claim = $this->claim($order, $actor, $reason);

        if ($claim['kind'] === 'unpaid') {
            return [
                'kind' => 'unpaid',
                'order' => $claim['order'],
                'payment' => null,
                'message' => 'Order dibatalkan.',
                'refunded' => false,
            ];
        }

        /** @var Payment $payment */
        $payment = $claim['payment'];
        $result = $this->askGateway($payment, $claim['refund']);

        if ($result['confirmed']) {
            try {
                $confirmed = $this->confirm($claim, $result);
            } catch (Throwable $e) {
                // Gateway sudah memproses dana. Efek samping eksternal tidak
                // bisa di-rollback; simpan bukti dan izinkan retry aman.
                $this->recordConfirmationFailure($claim, $result, $e);

                throw new PaymentException(
                    'Refund sudah dikonfirmasi gateway, tetapi konfirmasi lokal gagal. Retry aman dengan refund_key yang sama.',
                    502,
                    [
                        'payment_status' => PaymentStatus::RefundPending->value,
                        'gateway_source' => $result['source'],
                        'reference' => $result['reference'],
                        'local_error' => $e->getMessage(),
                    ],
                );
            }

            return [
                'kind' => 'refunded',
                'order' => $confirmed['order'],
                'payment' => $confirmed['payment'],
                'message' => 'Refund penuh berhasil dikonfirmasi. Order dibatalkan.',
                'refunded' => true,
            ];
        }

        $this->markFailure($claim, $result);

        throw new PaymentException(
            'Refund belum terkonfirmasi oleh payment gateway. Order tetap berstatus refund_pending dan bisa dicoba ulang.',
            502,
            [
                'payment_status' => PaymentStatus::RefundPending->value,
                'gateway_error' => $result['error'] ?? null,
            ],
        );
    }

    /**
     * Fase 1: preflight penuh + klaim dengan lock singkat. Tidak ada call gateway.
     *
     * @return array<string, mixed>
     */
    private function claim(Order $order, User $actor, ?string $reason): array
    {
        try {
            return DB::transaction(function () use ($order, $actor, $reason): array {
                // Urutan kunci payment → order sama seperti webhook dan OrderService.
                $lockedPayments = Payment::query()
                    ->where('order_id', $order->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->all();

                /** @var Order $lockedOrder */
                $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

                // Preflight memakai validator cancellation yang sama dengan
                // OrderService, sebelum ada efek samping ke gateway.
                $target = $this->orderService->preflightCancellation($lockedOrder, $actor, $lockedPayments);

                if ($target === null) {
                    $cancelled = $this->orderService->transition(
                        $lockedOrder,
                        OrderStatus::Cancelled,
                        $actor,
                        $reason,
                    );

                    return [
                        'kind' => 'unpaid',
                        'order' => $cancelled,
                        'payment' => null,
                    ];
                }

                $targetPayload = is_array($target->payload) ? $target->payload : [];
                $refund = RefundProof::snapshot($target);
                $amount = (int) $target->amount;

                if (($refund['status'] ?? null) === 'confirmed' && $target->status !== PaymentStatus::Refunded) {
                    throw new PaymentException(
                        'Refund sudah dikonfirmasi. Tidak ada permintaan baru yang dibuat.',
                        409,
                    );
                }

                if ($amount <= 0) {
                    throw new PaymentException('Nominal pembayaran tidak valid untuk refund.', 422);
                }

                if (isset($refund['amount']) && ! RefundProof::moneyEquals($refund['amount'], $amount)) {
                    throw new PaymentException('Snapshot refund tidak sesuai dengan total pembayaran.', 409);
                }

                // Snapshot dengan kunci eksplisit kosong ditolak. Kunci hanya
                // dibuat sekali bila snapshot refund memang belum memiliki key.
                if (RefundProof::hasStoredKey($target) && RefundProof::snapshotKey($target) === '') {
                    throw new PaymentException('Snapshot refund memiliki refund_key kosong.', 422);
                }

                $key = RefundProof::snapshotKey($target);

                if ($key === '') {
                    $key = RefundProof::makeKey($target);
                }

                $this->guardInFlight($refund);

                $attempt = max(
                    (int) ($refund['attempts'] ?? 0),
                    PaymentEvent::query()
                        ->where('payment_id', $target->id)
                        ->where('event_type', 'refund_attempt')
                        ->count(),
                ) + 1;

                $refund = array_merge($refund, [
                    'refund_key' => $key,
                    'target' => (string) ($targetPayload['transaction_id'] ?? $target->gateway_reference),
                    'amount' => $amount,
                    'status' => 'pending',
                    'attempts' => $attempt,
                    'reason' => $reason,
                    'in_flight' => true,
                    'in_flight_at' => now()->toIso8601String(),
                    'last_error' => null,
                ]);

                unset($refund['key']);

                $target->update([
                    'status' => PaymentStatus::RefundPending,
                    'payload' => array_merge($targetPayload, ['refund' => $refund]),
                ]);

                $event = PaymentEvent::query()->create([
                    'payment_id' => $target->id,
                    'gateway' => $target->gateway,
                    'event_key' => hash('sha256', implode('|', [
                        'refund-attempt',
                        $target->id,
                        $key,
                        $attempt,
                    ])),
                    'event_type' => 'refund_attempt',
                    'payload' => [
                        'outcome' => 'claimed',
                        'refund_key' => $key,
                        'target' => $refund['target'],
                        'amount' => $amount,
                        'attempt' => $attempt,
                        'actor_id' => (int) $actor->id,
                        'reason' => $reason,
                    ],
                    'processed_at' => null,
                ]);

                return [
                    'kind' => 'refund',
                    'order' => $lockedOrder,
                    'payment' => $target->fresh(),
                    'actor' => $actor,
                    'reason' => $reason,
                    'refund' => $refund,
                    'event' => $event,
                ];
            });
        } catch (PaymentException $e) {
            $this->recordPreflightFailure($order, $actor, $e);

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $refund
     */
    private function guardInFlight(array $refund): void
    {
        if (empty($refund['in_flight'])) {
            return;
        }

        $startedAt = isset($refund['in_flight_at'])
            ? Carbon::parse((string) $refund['in_flight_at'])
            : null;

        if ($startedAt !== null && $startedAt->gt(now()->subMinutes(self::IN_FLIGHT_TTL_MINUTES))) {
            throw new PaymentException(
                'Permintaan refund lain sedang diproses. Coba lagi setelah proses selesai.',
                409,
                ['refund_key' => $refund['refund_key'] ?? null],
            );
        }
    }

    /**
     * Fase 2: gateway. Tidak ada database transaction aktif di sini.
     *
     * @param  array<string, mixed>  $refund
     * @return array{confirmed: bool, source: string, error: ?string, raw: ?array<string, mixed>, reference: ?string, gateway_refund_key: ?string, status_error: ?string}
     */
    private function askGateway(Payment $payment, array $refund): array
    {
        $key = isset($refund['refund_key']) && is_string($refund['refund_key'])
            ? trim($refund['refund_key'])
            : '';
        $amount = (int) ($refund['amount'] ?? 0);

        if ($key === '') {
            throw new PaymentException('refund_key kosong; gateway tidak dipanggil.', 422);
        }

        if ($amount <= 0) {
            throw new PaymentException('Nominal refund tidak valid; gateway tidak dipanggil.', 422);
        }

        $storedKey = RefundProof::snapshotKey($payment);

        if ($storedKey !== '' && $storedKey !== $key) {
            throw new PaymentException('refund_key klaim tidak identik dengan snapshot tersimpan.', 409);
        }

        $statusError = null;

        // Cek dulu apakah refund sudah pernah acknowledged. Ini menyelamatkan
        // retry setelah timeout/jawaban gateway hilang.
        try {
            $status = $this->gateway->fetchStatus($payment);
            $rawStatus = is_array($status['raw'] ?? null) ? $status['raw'] : [];
            $found = RefundProof::findRefund($rawStatus, $key, $amount);

            if ($found !== null) {
                return $this->confirmedResult('status', $rawStatus, $found);
            }
        } catch (Throwable $e) {
            $statusError = $e->getMessage();
        }

        try {
            $raw = $this->gateway->refund($payment, $refund);
        } catch (Throwable $e) {
            // 406 "Duplicate refund ID" atau network error bisa terjadi setelah
            // provider menerima request. Verifikasi ulang sebelum melaporkan gagal.
            try {
                $status = $this->gateway->fetchStatus($payment);
                $rawStatus = is_array($status['raw'] ?? null) ? $status['raw'] : [];
                $found = RefundProof::findRefund($rawStatus, $key, $amount);

                if ($found !== null) {
                    return $this->confirmedResult('status_after_error', $rawStatus, $found);
                }
            } catch (Throwable) {
                // Biarkan error refund utama yang dilaporkan.
            }

            return [
                'confirmed' => false,
                'source' => 'refund_api',
                'error' => $e->getMessage(),
                'raw' => null,
                'reference' => null,
                'gateway_refund_key' => null,
                'status_error' => $statusError,
            ];
        }

        $found = RefundProof::findRefund($raw, $key, $amount);

        if ($found !== null) {
            return $this->confirmedResult('refund_api', $raw, $found);
        }

        // HTTP 200/2007 tanpa bukti refund dianggap ambigu. Retry berikutnya
        // akan bertanya status dengan kunci yang sama, bukan membuat kunci baru.
        return [
            'confirmed' => false,
            'source' => 'refund_api',
            'error' => 'Gateway belum mengonfirmasi refund. Jangan menganggap dana sudah kembali.',
            'raw' => $raw,
            'reference' => null,
            'gateway_refund_key' => null,
            'status_error' => $statusError,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array{refund_key: string, reference: string, amount: int}  $found
     * @return array{confirmed: bool, source: string, error: ?string, raw: array<string, mixed>, reference: ?string, gateway_refund_key: ?string, status_error: ?string}
     */
    private function confirmedResult(string $source, array $raw, array $found): array
    {
        return [
            'confirmed' => true,
            'source' => $source,
            'error' => null,
            'raw' => $raw,
            'reference' => $found['reference'] !== '' ? $found['reference'] : null,
            'gateway_refund_key' => $found['refund_key'],
            'status_error' => null,
        ];
    }

    /**
     * Fase 3a: refund terverifikasi. Update status + batalkan order di lock
     * yang sama, dengan urutan payment → order → event.
     *
     * @param  array<string, mixed>  $claim
     * @param  array<string, mixed>  $result
     * @return array{order: Order, payment: Payment}
     */
    private function confirm(array $claim, array $result): array
    {
        /** @var Order $confirmedOrder */
        $confirmedOrder = DB::transaction(function () use ($claim, $result): Order {
            /** @var Payment $payment */
            $payment = Payment::query()->whereKey($claim['payment']->id)->lockForUpdate()->firstOrFail();
            /** @var Order $order */
            $order = Order::whereKey($claim['order']->id)->lockForUpdate()->firstOrFail();
            /** @var PaymentEvent $event */
            $event = PaymentEvent::query()->whereKey($claim['event']->id)->lockForUpdate()->firstOrFail();

            if (! in_array($payment->status, [PaymentStatus::Paid, PaymentStatus::RefundPending, PaymentStatus::Refunded], true)) {
                throw new PaymentException('Status payment tidak memungkinkan konfirmasi refund.', 409);
            }

            $payload = is_array($payment->payload) ? $payment->payload : [];
            $refund = is_array($payload['refund'] ?? null) ? $payload['refund'] : $claim['refund'];
            $storedKey = isset($refund['refund_key']) && is_string($refund['refund_key'])
                ? trim($refund['refund_key'])
                : '';

            if ($storedKey === '') {
                throw new PaymentException('Snapshot refund tidak memiliki refund_key yang valid.', 422);
            }

            $gatewayKey = isset($result['gateway_refund_key']) && is_string($result['gateway_refund_key'])
                ? $result['gateway_refund_key']
                : '';

            if ($gatewayKey !== '' && $gatewayKey !== $storedKey) {
                throw new PaymentException('Bukti gateway memakai refund_key yang berbeda dengan klaim.', 409);
            }

            $refund['refund_key'] = $storedKey;
            unset($refund['key']);
            $refund['status'] = 'confirmed';
            $refund['in_flight'] = false;
            $refund['confirmed_at'] = now()->toIso8601String();
            $refund['last_error'] = null;
            $refund['gateway_reference'] = $result['reference'] ?? ($refund['gateway_reference'] ?? null);
            $refund['gateway_refund_key'] = $gatewayKey !== '' ? $gatewayKey : $storedKey;
            $refund['confirmed_by'] = $result['source'];
            $refund['amount'] = (int) $claim['refund']['amount'];
            $payload['refund'] = $refund;

            if ($payment->status !== PaymentStatus::Refunded) {
                $payment->update([
                    'status' => PaymentStatus::Refunded,
                    'payload' => $payload,
                ]);
            } else {
                $payment->update(['payload' => $payload]);
            }

            $event->forceFill([
                'payload' => array_merge(is_array($event->payload) ? $event->payload : [], [
                    'outcome' => 'confirmed',
                    'source' => $result['source'],
                    'reference' => $result['reference'],
                    'refund_key' => $storedKey,
                    'confirmed_at' => now()->toIso8601String(),
                ]),
                'processed_at' => now(),
            ])->save();

            if ($order->status === OrderStatus::Paid) {
                $this->orderService->transition(
                    $order,
                    OrderStatus::Cancelled,
                    $claim['actor'],
                    $claim['reason'],
                );
            }

            return $order->fresh();
        });

        return [
            'order' => $confirmedOrder,
            'payment' => $claim['payment']->fresh(),
        ];
    }

    /**
     * Fase 3b: gateway gagal/belum mengonfirmasi. Status tetap
     * refund_pending dan attempt dicatat sebagai gagal.
     *
     * @param  array<string, mixed>  $claim
     * @param  array<string, mixed>  $result
     */
    private function markFailure(array $claim, array $result): void
    {
        DB::transaction(function () use ($claim, $result): void {
            /** @var Payment $payment */
            $payment = Payment::query()->whereKey($claim['payment']->id)->lockForUpdate()->firstOrFail();
            /** @var PaymentEvent $event */
            $event = PaymentEvent::query()->whereKey($claim['event']->id)->lockForUpdate()->firstOrFail();

            $payload = is_array($payment->payload) ? $payment->payload : [];
            $refund = is_array($payload['refund'] ?? null) ? $payload['refund'] : $claim['refund'];
            $refund['refund_key'] = $claim['refund']['refund_key'] ?? ($refund['refund_key'] ?? '');
            unset($refund['key']);
            $refund['status'] = 'pending';
            $refund['in_flight'] = false;
            $refund['last_error'] = $result['error'] ?? 'Refund tidak terkonfirmasi.';
            $refund['last_checked_at'] = now()->toIso8601String();
            $payload['refund'] = $refund;

            $payment->update(['payload' => $payload]);

            $event->forceFill([
                'payload' => array_merge(is_array($event->payload) ? $event->payload : [], [
                    'outcome' => 'failed',
                    'source' => $result['source'],
                    'error' => $result['error'],
                    'status_error' => $result['status_error'] ?? null,
                    'raw' => $result['raw'],
                    'failed_at' => now()->toIso8601String(),
                ]),
                'processed_at' => now(),
            ])->save();
        });
    }

    /**
     * Audit kegagalan preflight dibuat di luar transaction yang di-rollback.
     */
    private function recordPreflightFailure(Order $order, User $actor, PaymentException $exception): void
    {
        try {
            $payment = Payment::query()->where('order_id', $order->id)->orderBy('id')->first();
            $eventKey = hash('sha256', implode('|', [
                'refund-preflight-failed',
                $order->id,
                $actor->id,
                $exception->getMessage(),
            ]));

            PaymentEvent::query()->firstOrCreate(
                ['event_key' => $eventKey],
                [
                    'payment_id' => $payment?->id,
                    'gateway' => PaymentGateway::Midtrans,
                    'event_type' => 'refund_preflight_failed',
                    'payload' => [
                        'outcome' => 'blocked_before_gateway',
                        'error' => $exception->getMessage(),
                        'status' => $exception->status,
                        'context' => $exception->context,
                        'actor_id' => (int) $actor->id,
                        'failed_at' => now()->toIso8601String(),
                    ],
                    'processed_at' => now(),
                ],
            );
        } catch (Throwable $auditError) {
            // Audit gagal tidak boleh menggantikan alasan preflight yang asli.
            report($auditError);
        }
    }

    /**
     * @param  array<string, mixed>  $claim
     * @param  array<string, mixed>  $result
     */
    private function recordConfirmationFailure(array $claim, array $result, Throwable $exception): void
    {
        try {
            $refundKey = isset($claim['refund']['refund_key']) ? (string) $claim['refund']['refund_key'] : '';
            $attempt = (int) ($claim['refund']['attempts'] ?? 0);
            $eventKey = hash('sha256', implode('|', [
                'gateway-confirmed-local-failed',
                $claim['payment']->id,
                $refundKey,
                $attempt,
            ]));

            DB::transaction(function () use ($claim, $result, $exception, $refundKey, $attempt, $eventKey): void {
                // Gateway sudah memproses dana. Lepaskan klaim in_flight supaya
                // retry berikutnya bisa mengambil bukti dari Status API dengan
                // kunci yang sama, tanpa menunggu TTL.
                $payment = Payment::query()->whereKey($claim['payment']->id)->lockForUpdate()->first();

                if ($payment !== null) {
                    $payload = is_array($payment->payload) ? $payment->payload : [];
                    $refund = is_array($payload['refund'] ?? null) ? $payload['refund'] : $claim['refund'];
                    $refund['refund_key'] = $refundKey;
                    $refund['in_flight'] = false;
                    $refund['last_error'] = $exception->getMessage();
                    $refund['last_checked_at'] = now()->toIso8601String();
                    $payload['refund'] = $refund;
                    $payment->update(['payload' => $payload]);
                }

                PaymentEvent::query()->firstOrCreate(
                    ['event_key' => $eventKey],
                    [
                        'payment_id' => $claim['payment']->id,
                        'gateway' => $claim['payment']->gateway,
                        'event_type' => 'gateway_confirmed_local_failed',
                        'payload' => [
                            'outcome' => 'recovery_required',
                            'refund_key' => $refundKey,
                            'source' => $result['source'],
                            'reference' => $result['reference'],
                            'error' => $exception->getMessage(),
                            'retry_policy' => 'fetch status with same refund_key before any new refund call',
                            'failed_at' => now()->toIso8601String(),
                        ],
                        'processed_at' => now(),
                    ],
                );
            });
        } catch (Throwable $auditError) {
            report($auditError);
        }
    }
}
