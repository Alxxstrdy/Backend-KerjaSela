<?php

namespace Database\Factories;

use App\Enums\JobApplicationStatus;
use App\Models\JobApplication;
use App\Models\JobPost;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JobApplication>
 */
class JobApplicationFactory extends Factory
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
            'worker_id' => User::factory(),
            'message' => fake()->paragraph(),
            'offered_price' => fake()->numberBetween(1, 20) * 100000,
            'status' => JobApplicationStatus::Pending,
            'applied_at' => now(),
            'responded_at' => null,
        ];
    }

    /**
     * Indicate that the application has been accepted.
     */
    public function accepted(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => JobApplicationStatus::Accepted,
            'responded_at' => now(),
        ]);
    }

    /**
     * Indicate that the application has been rejected.
     */
    public function rejected(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => JobApplicationStatus::Rejected,
            'responded_at' => now(),
        ]);
    }
}
