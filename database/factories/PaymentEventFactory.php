<?php

namespace Database\Factories;

use App\Enums\PaymentGateway;
use App\Models\PaymentEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentEvent>
 */
class PaymentEventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'payment_id' => null,
            'gateway' => PaymentGateway::Midtrans,
            'event_key' => fake()->unique()->sha256(),
            'event_type' => 'settlement',
            'payload' => [],
            'processed_at' => now(),
        ];
    }
}
