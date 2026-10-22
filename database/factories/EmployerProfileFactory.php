<?php

namespace Database\Factories;

use App\Models\EmployerProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployerProfile>
 */
class EmployerProfileFactory extends Factory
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
            'company_name' => fake()->unique()->company(),
            'description' => fake()->paragraph(),
            'logo_path' => null,
            'website' => 'https://'.fake()->domainName(),
            'city_id' => null,
            'rating_avg' => fake()->randomFloat(2, 3.5, 5),
            'rating_count' => fake()->numberBetween(0, 30),
            'is_active' => true,
        ];
    }
}
