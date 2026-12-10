<?php

namespace Tests\Unit;

use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Exceptions\PaymentException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\FeeService;
use App\Services\OrderService;
use App\Services\WalletService;
use PHPUnit\Framework\TestCase;

class PreWorkCancellationTest extends TestCase
{
    public function test_single_eligible_paid_payment_passes_preflight(): void
    {
        $order = $this->order(OrderStatus::Paid);
        $payment = $this->payment(1, PaymentStatus::Paid);

        $target = $this->service()->preflightCancellation($order, $this->user(1), [$payment]);

        $this->assertSame($payment, $target);
    }

    public function test_another_refund_pending_payment_blocks_before_gateway(): void
    {
        $order = $this->order(OrderStatus::Paid);

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('beberapa payment aktif');

        $this->service()->preflightCancellation($order, $this->user(1), [
            $this->payment(1, PaymentStatus::Paid),
            $this->payment(2, PaymentStatus::RefundPending),
        ]);
    }

    public function test_another_paid_payment_blocks_before_gateway(): void
    {
        $order = $this->order(OrderStatus::Paid);

        $this->expectException(PaymentException::class);

        $this->service()->preflightCancellation($order, $this->user(1), [
            $this->payment(1, PaymentStatus::Paid),
            $this->payment(2, PaymentStatus::Paid),
        ]);
    }

    public function test_explicit_empty_refund_key_blocks_before_gateway(): void
    {
        $order = $this->order(OrderStatus::Paid);
        $payment = $this->payment(1, PaymentStatus::Paid, ['refund_key' => '']);

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('refund_key kosong');

        $this->service()->preflightCancellation($order, $this->user(1), [$payment]);
    }

    public function test_inconsistent_refund_snapshot_blocks_before_gateway(): void
    {
        $order = $this->order(OrderStatus::Paid);
        $payment = $this->payment(1, PaymentStatus::Paid, [
            'refund_key' => 'refund-key-1',
            'amount' => 99000,
        ]);

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('Snapshot refund');

        $this->service()->preflightCancellation($order, $this->user(1), [$payment]);
    }

    public function test_tasker_started_blocks_before_gateway(): void
    {
        $order = $this->order(OrderStatus::Paid, true);

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('sudah mulai bekerja');

        $this->service()->preflightCancellation($order, $this->user(1), [
            $this->payment(1, PaymentStatus::Paid),
        ]);
    }

    public function test_non_owner_blocks_before_gateway(): void
    {
        $order = $this->order(OrderStatus::Paid);

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('pemilik order');

        $this->service()->preflightCancellation($order, $this->user(2), [
            $this->payment(1, PaymentStatus::Paid),
        ]);
    }

    public function test_paid_payment_on_unpaid_order_is_inconsistent(): void
    {
        $order = $this->order(OrderStatus::Created);

        $this->expectException(PaymentException::class);

        $this->service()->preflightCancellation($order, $this->user(1), [
            $this->payment(1, PaymentStatus::Paid),
        ]);
    }

    public function test_unpaid_order_with_only_failed_payment_can_be_cancelled_without_refund(): void
    {
        $order = $this->order(OrderStatus::Created);

        $result = $this->service()->preflightCancellation($order, $this->user(1), [
            $this->payment(1, PaymentStatus::Failed),
        ]);

        $this->assertNull($result);
    }

    private function service(): OrderService
    {
        return new OrderService(
            $this->createMock(WalletService::class),
            new FeeService(2000),
        );
    }

    private function order(OrderStatus $status, bool $started = false): Order
    {
        $attributes = [
            'id' => 10,
            'employer_id' => 1,
            'worker_id' => 2,
            'agreed_price' => 100000,
            'platform_fee' => 2000,
            'status' => $status,
        ];

        if ($started) {
            $attributes['started_at'] = '2026-11-28 00:00:00';
        }

        // Unit test murni: hindari cast datetime yang membutuhkan resolver DB.
        $order = new class extends Order
        {
            protected function casts(): array
            {
                return ['status' => OrderStatus::class];
            }
        };
        $order->setRawAttributes($attributes, true);

        return $order;
    }

    private function user(int $id): User
    {
        $user = new User;
        $user->forceFill(['id' => $id]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $refund
     */
    private function payment(int $id, PaymentStatus $status, array $refund = ['refund_key' => 'refund-key-1']): Payment
    {
        $payment = new Payment;
        $payment->forceFill([
            'id' => $id,
            'order_id' => 10,
            'gateway' => PaymentGateway::Midtrans,
            'gateway_reference' => 'FB-10-ABC'.$id,
            'status' => $status,
            'amount' => 102000,
            'fee' => 2000,
            'payload' => [
                'transaction_id' => 'trx-'.$id,
                'refund' => $refund,
            ],
        ]);

        return $payment;
    }
}
