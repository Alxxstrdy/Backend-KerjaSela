<?php

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Models\JobPost;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'job_id' => JobPost::factory(),
            'application_id' => null,
            'worker_id' => User::factory(),
            'employer_id' => User::factory(),
            'agreed_price' => fake()->numberBetween(1, 20) * 100000,
            'platform_fee' => 0,
            'status' => OrderStatus::Created,
            'due_at' => fake()->dateTimeBetween('now', '+14 days'),
            'paid_at' => null,
            'started_at' => null,
            'submitted_at' => null,
            'completed_at' => null,
            'cancelled_at' => null,
            'cancel_reason' => null,
        ];
    }

    /**
     * Indicate that the order has a specific status.
     */
    public function withStatus(OrderStatus $status): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => $status,
            'paid_at' => $status->value >= OrderStatus::Paid->value ? now() : null,
            'started_at' => in_array($status, [OrderStatus::InProgress, OrderStatus::Submitted, OrderStatus::Completed], true) ? now() : null,
            'submitted_at' => in_array($status, [OrderStatus::Submitted, OrderStatus::Completed], true) ? now() : null,
            'completed_at' => $status === OrderStatus::Completed ? now() : null,
            'cancelled_at' => $status === OrderStatus::Cancelled ? now() : null,
        ]);
    }
}
