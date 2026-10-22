<?php

namespace Database\Factories;

use App\Enums\BudgetType;
use App\Enums\JobStatus;
use App\Enums\WorkMode;
use App\Models\Category;
use App\Models\JobPost;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<JobPost>
 */
class JobPostFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $title = fake()->sentence(4);
        $budgetMin = fake()->numberBetween(1, 10) * 100000;
        $budgetMax = $budgetMin + fake()->numberBetween(1, 10) * 100000;

        return [
            'employer_id' => User::factory(),
            'title' => Str::title($title),
            'slug' => Str::slug($title).'-'.Str::lower(Str::random(8)),
            'description' => fake()->paragraphs(3, true),
            'category_id' => Category::factory(),
            'work_mode' => fake()->randomElement(WorkMode::cases()),
            'city_id' => null,
            'address' => fake()->address(),
            'budget_min' => $budgetMin,
            'budget_max' => $budgetMax,
            'budget_type' => fake()->randomElement(BudgetType::cases()),
            'deadline_at' => fake()->dateTimeBetween('now', '+30 days'),
            'spots_total' => fake()->numberBetween(1, 3),
            'spots_filled' => 0,
            'status' => JobStatus::Published,
            'requirements' => fake()->sentences(4),
            'published_at' => now(),
            'views_count' => fake()->numberBetween(0, 500),
        ];
    }

    /**
     * Indicate that the job post is still a draft.
     */
    public function draft(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => JobStatus::Draft,
            'published_at' => null,
        ]);
    }

    /**
     * Indicate that the job post is published.
     */
    public function published(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => JobStatus::Published,
            'published_at' => now(),
        ]);
    }

    /**
     * Indicate that the job post is closed.
     */
    public function closed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => JobStatus::Closed,
        ]);
    }
}
