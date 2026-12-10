<?php

namespace Tests\Unit;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use PHPUnit\Framework\TestCase;

class StatusTransitionTest extends TestCase
{
    public function test_payment_refund_transitions_are_explicit(): void
    {
        $this->assertTrue(PaymentStatus::Pending->canTransitionTo(PaymentStatus::Paid));
        $this->assertTrue(PaymentStatus::Paid->canTransitionTo(PaymentStatus::RefundPending));
        $this->assertTrue(PaymentStatus::Paid->canTransitionTo(PaymentStatus::Refunded));
        $this->assertTrue(PaymentStatus::RefundPending->canTransitionTo(PaymentStatus::Refunded));
        $this->assertFalse(PaymentStatus::RefundPending->canTransitionTo(PaymentStatus::Paid));
        $this->assertFalse(PaymentStatus::Refunded->canTransitionTo(PaymentStatus::Paid));
        $this->assertFalse(PaymentStatus::Expired->canTransitionTo(PaymentStatus::Paid));
        $this->assertFalse(PaymentStatus::Failed->canTransitionTo(PaymentStatus::Paid));
        $this->assertFalse(PaymentStatus::Paid->isFinal());
        $this->assertFalse(PaymentStatus::RefundPending->isFinal());
        $this->assertTrue(PaymentStatus::Refunded->isFinal());
    }

    public function test_cancellation_is_allowed_before_work_but_refund_is_service_gated(): void
    {
        $this->assertTrue(OrderStatus::Created->canTransitionTo(OrderStatus::Cancelled));
        $this->assertTrue(OrderStatus::Paid->canTransitionTo(OrderStatus::Cancelled));
        $this->assertFalse(OrderStatus::InProgress->canTransitionTo(OrderStatus::Cancelled));
        $this->assertFalse(OrderStatus::Submitted->canTransitionTo(OrderStatus::Cancelled));
        $this->assertTrue(OrderStatus::Paid->canTransitionTo(OrderStatus::InProgress));
    }
}
