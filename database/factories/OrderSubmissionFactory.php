<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderSubmission;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderSubmission>
 */
class OrderSubmissionFactory extends Factory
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
            'worker_id' => User::factory(),
            'note' => fake()->sentence(),
            'path' => 'submissions/'.fake()->unique()->uuid().'.zip',
            'mime' => 'application/zip',
            'size' => fake()->numberBetween(100000, 50000000),
            'revision_number' => 1,
        ];
    }
}
