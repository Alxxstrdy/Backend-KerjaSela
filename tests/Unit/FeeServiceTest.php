<?php

namespace Tests\Unit;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Services\FeeService;
use PHPUnit\Framework\TestCase;

/**
 * Test murni: tidak membootstrap aplikasi atau database. Fee disuntikkan lewat
 * constructor FeeService supaya perubahan config tidak perlu diakses di sini.
 */
class FeeServiceTest extends TestCase
{
    public function test_breakdown_uses_flat_client_fee_and_full_tasker_entitlement(): void
    {
        $service = new FeeService(2000);

        $this->assertSame([
            'job_price' => 100000,
            'platform_fee' => 2000,
            'total_payment' => 102000,
            'tasker_entitlement' => 100000,
        ], $service->breakdownFor(100000));
    }

    public function test_payment_snapshot_is_not_changed_by_later_config(): void
    {
        $order = new Order([
            'agreed_price' => 100000,
            'platform_fee' => 2000,
        ]);
        $payment = new Payment([
            'amount' => 102000,
            'fee' => 2000,
            'payload' => [
                'breakdown' => [
                    'job_price' => 100000,
                    'platform_fee' => 2000,
                    'total_payment' => 102000,
                    'tasker_entitlement' => 100000,
                ],
            ],
        ]);
        $payment->setRelation('order', $order);

        $before = (new FeeService(2000))->snapshotForPayment($payment);
        $after = (new FeeService(9999))->snapshotForPayment($payment);

        $this->assertSame($before, $after);
        $this->assertSame('payment_snapshot', $after['source']);
        $this->assertSame(102000, $after['total_payment']);
    }

    public function test_legacy_payment_keeps_its_original_tasker_entitlement(): void
    {
        $order = new Order([
            'agreed_price' => 100000,
            'platform_fee' => 5000,
        ]);
        $payment = new Payment([
            'status' => PaymentStatus::Paid,
            'amount' => 100000,
            'fee' => null,
            'payload' => null,
        ]);
        $payment->setRelation('order', $order);

        $snapshot = (new FeeService(2000))->snapshotForPayment($payment);

        $this->assertSame('legacy_fields', $snapshot['source']);
        $this->assertSame(100000, $snapshot['total_payment']);
        $this->assertSame(95000, $snapshot['tasker_entitlement']);
    }

    public function test_invalid_breakdown_is_rejected(): void
    {
        $service = new FeeService(2000);

        $this->assertFalse($service->isValidBreakdown([
            'job_price' => 100000,
            'platform_fee' => 2000,
            'total_payment' => 100000,
            'tasker_entitlement' => 100000,
        ]));
        $this->assertFalse($service->isValidBreakdown([
            'job_price' => 100000,
            'platform_fee' => 2000,
            'total_payment' => 102000,
            'tasker_entitlement' => 100000 - 2000,
        ]));
    }
}
