<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\WorkerProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorkerProfile>
 */
class WorkerProfileFactory extends Factory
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
            'headline' => fake()->sentence(6),
            'bio' => fake()->paragraph(),
            'city_id' => null,
            'skills' => fake()->randomElements(
                ['PHP', 'Laravel', 'React', 'TypeScript', 'MySQL', 'Figma', 'Copywriting', 'SEO'],
                fake()->numberBetween(2, 5),
            ),
            'rating_avg' => fake()->randomFloat(2, 3.5, 5),
            'rating_count' => fake()->numberBetween(0, 50),
            'completed_jobs_count' => fake()->numberBetween(0, 40),
            'is_active' => true,
        ];
    }
}
