<?php

namespace Database\Factories;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Profile>
 */
class ProfileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'headline' => fake()->optional()->sentence(4),
            'bio' => fake()->optional()->paragraph(),
            'city_id' => null,
            'skills' => null,
            'completed_jobs_count' => 0,
            'company_name' => fake()->optional()->company(),
            'company_description' => fake()->optional()->paragraph(),
            'company_logo_path' => null,
            'company_website' => fake()->optional()->url(),
            'rating_avg' => 0.00,
            'rating_count' => 0,
            'is_active' => true,
        ];
    }
}
