<?php

namespace Tests\Feature\Api\V1;

use App\Models\Category;
use App\Models\City;
use App\Models\EmployerProfile;
use App\Models\JobPost;
use App\Models\User;
use App\Models\WorkerProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MasterDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_returns_categories_latest_jobs_and_stats(): void
    {
        $employer = User::factory()->create();
        EmployerProfile::factory()->create(['user_id' => $employer->id]);

        $category = Category::factory()->create();
        JobPost::factory()->create([
            'employer_id' => $employer->id,
            'category_id' => $category->id,
        ]);

        $worker = User::factory()->create();
        WorkerProfile::factory()->create(['user_id' => $worker->id]);

        $response = $this->getJson('/api/v1/home');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'categories',
                    'latest_jobs',
                    'stats' => ['total_jobs', 'total_workers', 'total_employers', 'completed_orders'],
                ],
            ]);

        $this->assertSame(1, $response->json('data.stats.total_jobs'));
    }

    public function test_categories_endpoint_returns_tree_with_children(): void
    {
        $parent = Category::factory()->create();
        Category::factory()->child($parent->id)->create();

        $response = $this->getJson('/api/v1/categories');

        $response->assertOk()->assertJsonCount(1, 'data');

        $this->assertCount(1, $response->json('data.0.children'));
        $this->assertSame($parent->name, $response->json('data.0.name'));
    }

    public function test_cities_endpoint_can_filter_by_province(): void
    {
        City::factory()->create(['name' => 'Bandung', 'province' => 'Jawa Barat']);
        City::factory()->create(['name' => 'Denpasar', 'province' => 'Bali']);

        $this->getJson('/api/v1/cities')->assertOk()->assertJsonCount(2, 'data');

        $response = $this->getJson('/api/v1/cities?province=Bali');

        $response->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame('Denpasar', $response->json('data.0.name'));
    }
}
