<?php

namespace Database\Factories;

use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'gateway' => PaymentGateway::Midtrans,
            'gateway_reference' => 'FB-'.fake()->unique()->numerify('##########'),
            'status' => PaymentStatus::Pending,
            'method' => null,
            'amount' => fake()->numberBetween(1, 20) * 100000,
            'fee' => null,
            'payload' => null,
            'expires_at' => now()->addDay(),
            'paid_at' => null,
        ];
    }

    /**
     * Indicate that the payment has been settled.
     */
    public function paid(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => PaymentStatus::Paid,
            'method' => 'qris',
            'paid_at' => now(),
        ]);
    }
}
