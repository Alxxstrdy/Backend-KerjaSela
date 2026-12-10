<?php

namespace Tests\Feature\Api\V1;

use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Exceptions\InvalidOrderTransitionException;
use App\Exceptions\PaymentException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\Payments\PaymentGatewayContract;
use App\Services\RefundService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use RuntimeException;
use Tests\Doubles\FakePaymentGateway;
use Tests\TestCase;

/**
 * Semua test memakai gateway palsu dan DatabaseTransactions. Tidak ada request
 * ke Midtrans, refund, payout, migration, atau seeder yang dijalankan di sini.
 *
 * Catatan: test ini memerlukan driver DB terisolasi. Jika environment tidak
 * memiliki pdo_sqlite / test DB lain, eksekusi gagal di bootstrap dan tidak
 * boleh diklaim lulus.
 */
class PaymentFundFlowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('payment.platform_fee', 2000);
    }

    public function test_payment_creation_snapshots_fee_and_reuses_pending_transaction(): void
    {
        $gateway = new FakePaymentGateway;
        $this->app->instance(PaymentGatewayContract::class, $gateway);

        // Order lama dengan fee persentase diselaraskan saat transaksi baru dibuat.
        $order = Order::factory()->create([
            'agreed_price' => 100000,
            'platform_fee' => 5000,
            'status' => OrderStatus::Created,
        ]);

        $service = $this->app->make(PaymentService::class);
        $first = $service->createForOrder($order);
        $this->assertSame(102000, (int) $first->amount);
        $this->assertSame(2000, (int) $first->fee);
        $this->assertSame([
            'job_price' => 100000,
            'platform_fee' => 2000,
            'total_payment' => 102000,
            'tasker_entitlement' => 100000,
        ], $first->payload['breakdown']);
        $this->assertSame(2000, (int) $order->fresh()->platform_fee);
        $this->assertCount(1, $gateway->createdTransactions);

        $second = $service->createForOrder($order->fresh());
        $this->assertSame($first->id, $second->id);
        $this->assertCount(1, $gateway->createdTransactions);
    }

    public function test_duplicate_webhook_is_idempotent_and_does_not_credit_wallet(): void
    {
        [$order, $payment] = $this->makePaymentOrder();
        $service = $this->app->make(PaymentService::class);
        $payload = $this->notificationPayload($payment, 'settlement', (string) $payment->amount);

        $first = $service->handleNotification($payload);
        // Tanda tangan yang sama dengan huruf besar/kecil berbeda tidak boleh
        // membuat event kedua.
        $payload['signature_key'] = strtoupper($payload['signature_key']);
        $second = $service->handleNotification($payload);

        $this->assertSame(PaymentStatus::Paid, $first->status);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
        $this->assertSame(1, PaymentEvent::query()->where('payment_id', $payment->id)->count());
        $this->assertNotNull(
            PaymentEvent::query()->where('payment_id', $payment->id)->first()->processed_at,
        );
        $this->assertSame(0, WalletTransaction::query()
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->count());
    }

    public function test_webhook_with_wrong_amount_is_rejected_and_stays_retryable(): void
    {
        [$order, $payment] = $this->makePaymentOrder();
        $service = $this->app->make(PaymentService::class);
        $payload = $this->notificationPayload($payment, 'settlement', '1');

        try {
            $service->handleNotification($payload);
            $this->fail('Nominal yang tidak cocok seharusnya ditolak.');
        } catch (PaymentException $exception) {
            $this->assertSame(422, $exception->status);
        }

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Created, $order->fresh()->status);
        $this->assertSame(0, PaymentEvent::query()->where('payment_id', $payment->id)->count());
    }

    public function test_webhook_with_unknown_order_id_is_rejected_without_side_effects(): void
    {
        $this->app->instance(PaymentGatewayContract::class, new FakePaymentGateway);
        $service = $this->app->make(PaymentService::class);
        $payload = [
            'order_id' => 'FB-UNKNOWN-ORDER',
            'transaction_status' => 'settlement',
            'status_code' => '200',
            'gross_amount' => '102000',
            'signature_key' => 'test-signature',
        ];

        try {
            $service->handleNotification($payload);
            $this->fail('order_id yang tidak dikenal seharusnya ditolak.');
        } catch (PaymentException $exception) {
            $this->assertSame(404, $exception->status);
        }

        $this->assertSame(0, PaymentEvent::query()->count());
    }

    public function test_expired_payment_cannot_be_revived_by_late_settlement(): void
    {
        [, $payment] = $this->makePaymentOrder();
        $service = $this->app->make(PaymentService::class);

        $service->handleNotification(
            $this->notificationPayload($payment, 'expire', (string) $payment->amount),
        );

        $late = $this->notificationPayload($payment, 'settlement', (string) $payment->amount);
        $late['transaction_id'] = 'late-transaction';

        try {
            $service->handleNotification($late);
            $this->fail('Late payment seharusnya diblokir.');
        } catch (PaymentException $exception) {
            $this->assertSame(409, $exception->status);
        }

        $this->assertSame(PaymentStatus::Expired, $payment->fresh()->status);
    }

    public function test_cancellation_after_payment_is_blocked(): void
    {
        [$order, $payment] = $this->makePaymentOrder();
        $service = $this->app->make(PaymentService::class);
        $service->handleNotification(
            $this->notificationPayload($payment, 'settlement', (string) $payment->amount),
        );

        try {
            $this->app->make(OrderService::class)->transition(
                $order->fresh(),
                OrderStatus::Cancelled,
                $order->employer,
                'Batal setelah bayar.',
            );
            $this->fail('Pembatalan setelah pembayaran seharusnya diblokir.');
        } catch (PaymentException $exception) {
            $this->assertSame(409, $exception->status);
        }

        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
    }

    public function test_tasker_is_credited_once_with_full_job_price(): void
    {
        $worker = User::factory()->create();
        $order = Order::factory()->create([
            'worker_id' => $worker->id,
            'agreed_price' => 100000,
            'platform_fee' => 2000,
            'status' => OrderStatus::Submitted,
        ]);
        Payment::factory()->create([
            'order_id' => $order->id,
            'gateway' => PaymentGateway::Midtrans,
            'status' => PaymentStatus::Paid,
            'amount' => 102000,
            'fee' => 2000,
            'paid_at' => now(),
            'payload' => [
                'breakdown' => [
                    'job_price' => 100000,
                    'platform_fee' => 2000,
                    'total_payment' => 102000,
                    'tasker_entitlement' => 100000,
                ],
            ],
        ]);

        $service = $this->app->make(OrderService::class);
        $service->transition($order, OrderStatus::Completed, $order->employer);

        $credit = WalletTransaction::query()
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->where('type', 'credit')
            ->firstOrFail();

        $this->assertSame(100000, (int) $credit->amount);
        $this->assertSame('client', $credit->meta['platform_fee_payer']);
        $this->assertSame(1, WalletTransaction::query()
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->count());

        try {
            $service->transition($order->fresh(), OrderStatus::Completed, $order->employer);
            $this->fail('Approval ganda seharusnya ditolak.');
        } catch (InvalidOrderTransitionException) {
            // Status completed sudah final; kredit tidak boleh berulang.
        }

        $this->assertSame(1, WalletTransaction::query()
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->count());
    }

    public function test_full_refund_includes_fee_and_keeps_tasker_uncredited(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);

        $result = $this->app->make(RefundService::class)->cancelBeforeWork(
            $order->fresh(),
            $order->employer,
            'Batal sebelum Tasker mulai.',
        );

        $freshPayment = $payment->fresh();
        $this->assertTrue($result['refunded']);
        $this->assertSame(PaymentStatus::Refunded, $freshPayment->status);
        $this->assertSame(OrderStatus::Cancelled, $result['order']->status);
        // 100.000 job + 2.000 fee = 102.000 refund.
        $this->assertSame(102000, (int) $freshPayment->payload['refund']['amount']);
        $this->assertCount(1, $gateway->refundCalls);
        $this->assertSame(102000, $gateway->refundCalls[0]['amount']);
        $this->assertSame(
            $freshPayment->payload['refund']['refund_key'],
            $gateway->refundCalls[0]['refund_key'],
        );
        $this->assertNotSame('', (string) $freshPayment->payload['refund']['refund_key']);
        $this->assertSame(0, WalletTransaction::query()
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->count());
        $this->assertSame(1, PaymentEvent::query()
            ->where('payment_id', $payment->id)
            ->where('event_type', 'refund_attempt')
            ->whereNotNull('processed_at')
            ->count());
        // Factory tidak membuat history "created"; yang diuji adalah transisi
        // yang benar-benar terjadi: payment lunas lalu refund terverifikasi.
        $this->assertSame([
            OrderStatus::Paid,
            OrderStatus::Cancelled,
        ], $order->statusHistories()->orderBy('id')->get()->pluck('to_status')->all());
    }

    public function test_worker_cannot_cancel_paid_order(): void
    {
        [$order, $payment] = $this->makePaymentOrder();
        $this->markPaid($payment);

        $this->actingAs($order->worker)
            ->postJson('/api/v1/orders/'.$order->id.'/cancel', ['reason' => 'Batal dari Tasker.'])
            ->assertForbidden();

        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
    }

    public function test_cancellation_after_tasker_started_is_rejected(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);

        $this->app->make(OrderService::class)->transition(
            $order->fresh(),
            OrderStatus::InProgress,
            $order->worker,
        );

        try {
            $this->app->make(RefundService::class)->cancelBeforeWork(
                $order->fresh(),
                $order->employer,
                'Terlambat.',
            );
            $this->fail('Pembatalan setelah Tasker mulai seharusnya ditolak.');
        } catch (PaymentException $exception) {
            $this->assertSame(409, $exception->status);
        }

        $this->assertSame(OrderStatus::InProgress, $order->fresh()->status);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertCount(0, $gateway->refundCalls);
        $this->assertSame(1, PaymentEvent::query()
            ->where('event_type', 'refund_preflight_failed')
            ->count());
    }

    public function test_payment_not_successful_is_not_refunded(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);

        try {
            $this->app->make(RefundService::class)->cancelBeforeWork(
                $order->fresh(),
                $order->employer,
                'Belum bayar.',
            );
            $this->fail('Payment pending seharusnya menunggu konfirmasi.');
        } catch (PaymentException $exception) {
            $this->assertSame(409, $exception->status);
        }

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Created, $order->fresh()->status);
        $this->assertCount(0, $gateway->refundCalls);
    }

    public function test_gateway_failure_keeps_refund_pending_and_records_failure(): void
    {
        $gateway = new FakePaymentGateway;
        $gateway->refundThrows = true;
        $gateway->refundExceptionMessage = 'Saldo merchant tidak cukup.';
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);

        try {
            $this->app->make(RefundService::class)->cancelBeforeWork(
                $order->fresh(),
                $order->employer,
                'Gagal gateway.',
            );
            $this->fail('Refund gagal seharusnya melempar exception.');
        } catch (PaymentException $exception) {
            $this->assertSame(502, $exception->status);
        }

        $this->assertSame(PaymentStatus::RefundPending, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
        $event = PaymentEvent::query()
            ->where('payment_id', $payment->id)
            ->where('event_type', 'refund_attempt')
            ->firstOrFail();
        $this->assertSame('failed', $event->payload['outcome']);
        $this->assertSame('Saldo merchant tidak cukup.', $event->payload['error']);
        $this->assertNotNull($event->processed_at);
    }

    public function test_duplicate_refund_webhook_is_idempotent(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);
        $this->seedRefundKey($payment, 'refund-key-'.$payment->id);
        $this->setVerifiedRefundStatus($gateway, $payment, 'refund-key-'.$payment->id);

        $service = $this->app->make(PaymentService::class);
        $payload = $this->refundNotificationPayload($payment, 'refund-key-'.$payment->id);
        $first = $service->handleNotification($payload);
        $second = $service->handleNotification($payload);

        $this->assertSame(PaymentStatus::Refunded, $first->status);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(1, PaymentEvent::query()
            ->where('payment_id', $payment->id)
            ->where('event_type', 'refund')
            ->count());
        $this->assertCount(0, $gateway->refundCalls);
        $this->assertSame(0, WalletTransaction::query()
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->count());
    }

    public function test_partial_refund_webhook_is_rejected(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);
        $this->setVerifiedRefundStatus($gateway, $payment, 'partial-'.$payment->id);

        $payload = $this->refundNotificationPayload($payment, 'partial-'.$payment->id);
        $payload['refund_amount'] = (string) ((int) $payment->amount - 1);

        try {
            $this->app->make(PaymentService::class)->handleNotification($payload);
            $this->fail('Refund parsial seharusnya ditolak.');
        } catch (PaymentException $exception) {
            $this->assertSame(422, $exception->status);
        }

        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
    }

    public function test_refund_webhook_after_work_started_is_rejected(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);
        $this->setVerifiedRefundStatus($gateway, $payment, 'late-refund-'.$payment->id);

        $this->app->make(OrderService::class)->transition(
            $order->fresh(),
            OrderStatus::InProgress,
            $order->worker,
        );

        try {
            $this->app->make(PaymentService::class)->handleNotification(
                $this->refundNotificationPayload($payment, 'late-refund-'.$payment->id),
            );
            $this->fail('Refund setelah pekerjaan dimulai seharusnya ditolak.');
        } catch (PaymentException $exception) {
            $this->assertSame(409, $exception->status);
        }

        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(OrderStatus::InProgress, $order->fresh()->status);
    }

    public function test_concurrent_refund_claim_is_blocked_while_in_flight(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);

        $payload = $payment->payload;
        $payload['refund'] = [
            'refund_key' => 'refund-key-'.$payment->id,
            'amount' => (int) $payment->amount,
            'status' => 'pending',
            'attempts' => 1,
            'in_flight' => true,
            'in_flight_at' => now()->toIso8601String(),
        ];
        $payment->update(['status' => PaymentStatus::RefundPending, 'payload' => $payload]);

        try {
            $this->app->make(RefundService::class)->cancelBeforeWork(
                $order->fresh(),
                $order->employer,
                'Retry bersamaan.',
            );
            $this->fail('Klaim refund bersamaan seharusnya ditolak.');
        } catch (PaymentException $exception) {
            $this->assertSame(409, $exception->status);
        }

        $this->assertCount(0, $gateway->refundCalls);
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
    }

    public function test_retry_uses_same_refund_key_and_never_double_refunds(): void
    {
        $gateway = new FakePaymentGateway;
        $gateway->refundThrows = true;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);

        try {
            $this->app->make(RefundService::class)->cancelBeforeWork(
                $order->fresh(),
                $order->employer,
                'Retry aman.',
            );
        } catch (PaymentException) {
            // Percobaan pertama gagal; status tetap refund_pending.
        }

        $firstKey = $payment->fresh()->payload['refund']['refund_key'];
        $gateway->refundThrows = false;
        $result = $this->app->make(RefundService::class)->cancelBeforeWork(
            $order->fresh(),
            $order->employer,
            'Retry aman.',
        );

        $this->assertTrue($result['refunded']);
        $this->assertCount(2, $gateway->refundCalls);
        $this->assertSame($gateway->refundCalls[0]['refund_key'], $gateway->refundCalls[1]['refund_key']);
        $this->assertSame($firstKey, $payment->fresh()->payload['refund']['refund_key']);
        $this->assertSame(102000, $gateway->refundCalls[1]['amount']);
        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(2, PaymentEvent::query()
            ->where('payment_id', $payment->id)
            ->where('event_type', 'refund_attempt')
            ->whereNotNull('processed_at')
            ->count());
        $this->assertSame(0, WalletTransaction::query()
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->count());
    }

    public function test_gateway_receives_canonical_refund_key_identical_to_snapshot(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);

        $this->app->make(RefundService::class)->cancelBeforeWork(
            $order->fresh(),
            $order->employer,
            'Key canonical.',
        );

        $snapshotKey = $payment->fresh()->payload['refund']['refund_key'];
        $this->assertNotSame('', (string) $snapshotKey);
        $this->assertArrayHasKey('refund_key', $payment->fresh()->payload['refund']);
        $this->assertArrayNotHasKey('key', $payment->fresh()->payload['refund']);
        $this->assertSame($snapshotKey, $gateway->refundCalls[0]['refund_key']);
    }

    public function test_explicit_empty_refund_key_is_rejected_before_gateway_call(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);

        $payload = $payment->payload;
        $payload['refund'] = [
            'refund_key' => '',
            'amount' => (int) $payment->amount,
            'status' => 'pending',
        ];
        $payment->update(['status' => PaymentStatus::RefundPending, 'payload' => $payload]);

        try {
            $this->app->make(RefundService::class)->cancelBeforeWork(
                $order->fresh(),
                $order->employer,
                'Key kosong.',
            );
            $this->fail('refund_key kosong seharusnya ditolak.');
        } catch (PaymentException $exception) {
            $this->assertSame(422, $exception->status);
        }

        $this->assertCount(0, $gateway->refundCalls);
        $this->assertSame(PaymentStatus::RefundPending, $payment->fresh()->status);
    }

    public function test_ambiguous_gateway_response_uses_status_before_another_refund_call(): void
    {
        $gateway = new FakePaymentGateway;
        $gateway->refundResponse['status_code'] = '2007';
        $gateway->statusResponses = [
            $this->emptyStatusResponse(),
        ];
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);

        try {
            $this->app->make(RefundService::class)->cancelBeforeWork(
                $order->fresh(),
                $order->employer,
                'Respons ambigu.',
            );
            $this->fail('Respons ambigu tidak boleh dinyatakan sukses.');
        } catch (PaymentException $exception) {
            $this->assertSame(502, $exception->status);
        }

        $this->assertCount(1, $gateway->refundCalls);

        $key = $payment->fresh()->payload['refund']['refund_key'];
        $gateway->statusResponse = $this->verifiedStatusResponse($payment, $key);

        $result = $this->app->make(RefundService::class)->cancelBeforeWork(
            $order->fresh(),
            $order->employer,
            'Respons ambigu.',
        );

        $this->assertTrue($result['refunded']);
        $this->assertCount(1, $gateway->refundCalls);
        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);
    }

    public function test_gateway_error_with_verified_status_is_confirmed_not_failure(): void
    {
        $gateway = new FakePaymentGateway;
        $gateway->refundThrows = true;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);

        $key = 'refund-key-'.$payment->id;
        $this->seedRefundKey($payment, $key);
        $gateway->statusResponses = [
            $this->emptyStatusResponse(),
            $this->verifiedStatusResponse($payment, $key),
        ];

        $result = $this->app->make(RefundService::class)->cancelBeforeWork(
            $order->fresh(),
            $order->employer,
            'Error tapi terverifikasi.',
        );

        $this->assertTrue($result['refunded']);
        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);
        $this->assertSame('status_after_error', $payment->fresh()->payload['refund']['confirmed_by']);
    }

    public function test_refund_webhook_without_provider_refund_proof_is_rejected(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);
        $gateway->statusResponse = [
            'status' => 'settlement',
            'method' => 'qris',
            'raw' => [
                'status_code' => '200',
                'order_id' => $payment->gateway_reference,
                'transaction_id' => 'trx-'.$payment->id.'-settlement',
                'transaction_status' => 'settlement',
            ],
        ];

        try {
            $this->app->make(PaymentService::class)->handleNotification(
                $this->refundNotificationPayload($payment, 'unverified-'.$payment->id),
            );
            $this->fail('Webhook tanpa bukti Status API seharusnya ditolak.');
        } catch (PaymentException $exception) {
            $this->assertSame(409, $exception->status);
        }

        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
        $this->assertSame('failed', PaymentEvent::query()
            ->where('payment_id', $payment->id)
            ->where('event_type', 'refund')
            ->firstOrFail()->payload['outcome']);
    }

    public function test_refund_webhook_with_wrong_provider_amount_is_rejected(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);
        $status = $this->verifiedStatusResponse($payment, 'refund-key-'.$payment->id);
        $status['raw']['refunds'][0]['refund_amount'] = '1';
        $gateway->statusResponse = $status;

        try {
            $this->app->make(PaymentService::class)->handleNotification(
                $this->refundNotificationPayload($payment, 'refund-key-'.$payment->id),
            );
            $this->fail('Nominal refund provider yang salah seharusnya ditolak.');
        } catch (PaymentException $exception) {
            $this->assertSame(409, $exception->status);
        }

        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
    }

    public function test_refund_webhook_with_transaction_mismatch_is_rejected(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);
        $status = $this->verifiedStatusResponse($payment, 'refund-key-'.$payment->id);
        $status['raw']['transaction_id'] = 'another-transaction';
        $gateway->statusResponse = $status;

        try {
            $this->app->make(PaymentService::class)->handleNotification(
                $this->refundNotificationPayload($payment, 'refund-key-'.$payment->id),
            );
            $this->fail('Transaksi provider yang berbeda seharusnya ditolak.');
        } catch (PaymentException $exception) {
            $this->assertSame(409, $exception->status);
        }

        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
    }

    public function test_refund_webhook_with_provider_key_mismatch_is_rejected(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);
        $this->setVerifiedRefundStatus($gateway, $payment, 'provider-key');

        $payload = $this->refundNotificationPayload($payment, 'webhook-key');
        $payload['payload'] = $payment->payload;

        try {
            $this->app->make(PaymentService::class)->handleNotification($payload);
            $this->fail('refund_key yang tidak cocok seharusnya ditolak.');
        } catch (PaymentException $exception) {
            $this->assertSame(409, $exception->status);
        }

        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
    }

    public function test_status_api_timeout_is_audited_and_does_not_mark_refunded(): void
    {
        $gateway = new FakePaymentGateway;
        $gateway->statusThrows = true;
        $gateway->statusExceptionMessage = 'Status API timeout.';
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);
        $gateway->statusThrows = true;

        try {
            $this->app->make(PaymentService::class)->handleNotification(
                $this->refundNotificationPayload($payment, 'timeout-'.$payment->id),
            );
            $this->fail('Timeout verifikasi seharusnya ditolak.');
        } catch (PaymentException $exception) {
            $this->assertSame(502, $exception->status);
        }

        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
        $event = PaymentEvent::query()
            ->where('payment_id', $payment->id)
            ->where('event_type', 'refund')
            ->firstOrFail();
        $this->assertSame('verification', $event->payload['stage']);
        $this->assertSame('Status API timeout.', $event->payload['context']['gateway_error']);
        $this->assertNull($event->processed_at);
    }

    public function test_another_refund_pending_payment_blocks_refund_preflight(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);
        $this->createExtraPayment($order, PaymentStatus::RefundPending);

        try {
            $this->app->make(RefundService::class)->cancelBeforeWork(
                $order->fresh(),
                $order->employer,
                'Ada refund lain.',
            );
            $this->fail('Payment refund_pending tambahan seharusnya memblokir.');
        } catch (PaymentException $exception) {
            $this->assertSame(409, $exception->status);
        }

        $this->assertCount(0, $gateway->refundCalls);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
    }

    public function test_another_paid_payment_blocks_refund_preflight(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);
        $this->createExtraPayment($order, PaymentStatus::Paid);

        try {
            $this->app->make(RefundService::class)->cancelBeforeWork(
                $order->fresh(),
                $order->employer,
                'Ada payment lunas lain.',
            );
            $this->fail('Payment paid tambahan seharusnya memblokir.');
        } catch (PaymentException $exception) {
            $this->assertSame(409, $exception->status);
        }

        $this->assertCount(0, $gateway->refundCalls);
    }

    public function test_inconsistent_payment_blocks_refund_preflight(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);
        $payload = $payment->payload;
        $payload['refund'] = [
            'refund_key' => 'refund-key-'.$payment->id,
            'amount' => 1,
        ];
        $payment->update(['payload' => $payload]);

        try {
            $this->app->make(RefundService::class)->cancelBeforeWork(
                $order->fresh(),
                $order->employer,
                'Snapshot tidak konsisten.',
            );
            $this->fail('Snapshot yang tidak konsisten seharusnya memblokir.');
        } catch (PaymentException $exception) {
            $this->assertSame(409, $exception->status);
        }

        $this->assertCount(0, $gateway->refundCalls);
    }

    public function test_gateway_confirmed_but_local_confirmation_failure_has_recovery_trail(): void
    {
        $gateway = new FakePaymentGateway;
        [$order, $payment] = $this->makePaymentOrder($gateway);
        $this->markPaid($payment);

        $realOrderService = $this->app->make(OrderService::class);
        $key = 'refund-key-'.$payment->id;
        $this->seedRefundKey($payment, $key);
        $gateway->statusResponses = [$this->emptyStatusResponse()];
        $gateway->onRefund = function () use ($gateway, $payment, $key): void {
            $gateway->statusResponse = $this->verifiedStatusResponse($payment, $key);
        };

        $mockOrderService = $this->getMockBuilder(OrderService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['preflightCancellation', 'transition'])
            ->getMock();
        $mockOrderService->method('preflightCancellation')->willReturn($payment->fresh());
        $mockOrderService->method('transition')->willThrowException(
            new RuntimeException('Simulasi kegagalan konfirmasi lokal.'),
        );
        $this->app->instance(OrderService::class, $mockOrderService);
        $this->app->forgetInstance(RefundService::class);

        try {
            $this->app->make(RefundService::class)->cancelBeforeWork(
                $order->fresh(),
                $order->employer,
                'Konfirmasi lokal gagal.',
            );
            $this->fail('Kegagalan konfirmasi lokal seharusnya melempar exception.');
        } catch (PaymentException $exception) {
            $this->assertSame(502, $exception->status);
            $this->assertSame('Simulasi kegagalan konfirmasi lokal.', $exception->context['local_error']);
        }

        $audit = PaymentEvent::query()
            ->where('event_type', 'gateway_confirmed_local_failed')
            ->firstOrFail();
        $this->assertSame('recovery_required', $audit->payload['outcome']);
        $this->assertSame($key, $audit->payload['refund_key']);
        $this->assertSame(PaymentStatus::RefundPending, $payment->fresh()->status);

        $this->app->instance(OrderService::class, $realOrderService);
        $this->app->forgetInstance(RefundService::class);

        $recovered = $this->app->make(RefundService::class)->cancelBeforeWork(
            $order->fresh(),
            $order->employer,
            'Konfirmasi lokal gagal.',
        );

        $this->assertTrue($recovered['refunded']);
        $this->assertCount(1, $gateway->refundCalls);
        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
    }

    /**
     * @return array{0: Order, 1: Payment}
     */
    private function makePaymentOrder(?FakePaymentGateway $gateway = null): array
    {
        $gateway ??= new FakePaymentGateway;
        $this->app->instance(PaymentGatewayContract::class, $gateway);

        $order = Order::factory()->create([
            'agreed_price' => 100000,
            'platform_fee' => 2000,
            'status' => OrderStatus::Created,
        ]);

        /** @var Payment $payment */
        $payment = $this->app->make(PaymentService::class)->createForOrder($order);

        return [$order, $payment];
    }

    /**
     * @return array<string, mixed>
     */
    private function notificationPayload(Payment $payment, string $status, string $grossAmount): array
    {
        return [
            'order_id' => $payment->gateway_reference,
            'transaction_id' => 'trx-'.$payment->id.'-'.$status,
            'transaction_status' => $status,
            'status_code' => '200',
            'gross_amount' => $grossAmount,
            'signature_key' => 'test-signature',
            'payment_type' => 'qris',
        ];
    }

    private function markPaid(Payment $payment): void
    {
        $this->app->make(PaymentService::class)->handleNotification(
            $this->notificationPayload($payment, 'settlement', (string) $payment->amount),
        );
    }

    private function seedRefundKey(Payment $payment, string $key): void
    {
        $payload = $payment->fresh()->payload;
        $payload['refund'] = [
            'refund_key' => $key,
            'amount' => (int) $payment->amount,
            'status' => 'pending',
        ];
        $payment->update(['payload' => $payload]);
    }

    /**
     * @return array<string, mixed>
     */
    private function refundNotificationPayload(Payment $payment, string $refundKey): array
    {
        $payload = $this->notificationPayload($payment, 'refund', (string) $payment->amount);
        // Notifikasi refund Midtrans membawa transaction_id transaksi asli,
        // bukan ID turunan dari status "refund".
        $payload['transaction_id'] = (string) (
            $payment->fresh()->payload['transaction_id']
            ?? ('trx-'.$payment->id.'-settlement')
        );
        $payload['refund_key'] = $refundKey;
        $payload['refund_amount'] = (string) $payment->amount;

        return $payload;
    }

    private function setVerifiedRefundStatus(
        FakePaymentGateway $gateway,
        Payment $payment,
        string $refundKey,
        ?int $amount = null,
    ): void {
        $gateway->statusResponse = $this->verifiedStatusResponse($payment, $refundKey, $amount);
    }

    /**
     * @return array{status: string, method: ?string, raw: array<string, mixed>}
     */
    private function verifiedStatusResponse(
        Payment $payment,
        string $refundKey,
        ?int $amount = null,
    ): array {
        $amount ??= (int) $payment->amount;

        return [
            'status' => 'refund',
            'method' => 'qris',
            'raw' => [
                'status_code' => '200',
                'order_id' => $payment->gateway_reference,
                'transaction_id' => 'trx-'.$payment->id.'-settlement',
                'transaction_status' => 'refund',
                'refund_amount' => (string) $amount,
                'refunds' => [[
                    'refund_key' => $refundKey,
                    'refund_amount' => (string) $amount,
                    'bank_confirmed_at' => '2026-11-28 00:00:00',
                ]],
            ],
        ];
    }

    /**
     * @return array{status: string, method: ?string, raw: array<string, mixed>}
     */
    private function emptyStatusResponse(): array
    {
        return [
            'status' => '',
            'method' => null,
            'raw' => [],
        ];
    }

    private function createExtraPayment(Order $order, PaymentStatus $status): Payment
    {
        return Payment::factory()->create([
            'order_id' => $order->id,
            'gateway' => PaymentGateway::Midtrans,
            'gateway_reference' => 'FB-EXTRA-'.$order->id,
            'status' => $status,
            'amount' => 102000,
            'fee' => 2000,
            'payload' => [
                'transaction_id' => 'trx-extra-'.$order->id,
                'refund' => ['refund_key' => 'extra-'.$order->id, 'amount' => 102000],
            ],
        ]);
    }
}
