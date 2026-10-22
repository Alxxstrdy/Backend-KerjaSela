<?php

namespace Tests\Feature\Api\V1;

use App\Enums\JobStatus;
use App\Models\Category;
use App\Models\JobPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\V1\Concerns\AuthenticatesWithApiToken;
use Tests\TestCase;

class JobTest extends TestCase
{
    use AuthenticatesWithApiToken;
    use RefreshDatabase;

    public function test_job_listing_only_returns_published_jobs(): void
    {
        JobPost::factory()->create(['status' => JobStatus::Published]);
        JobPost::factory()->draft()->create();

        $response = $this->getJson('/api/v1/jobs');

        $response->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame(JobStatus::Published->value, $response->json('data.0.status'));
    }

    public function test_job_listing_can_be_filtered_by_keyword_and_mode(): void
    {
        JobPost::factory()->create(['title' => 'Desain Logo Kedai', 'work_mode' => 'online']);
        JobPost::factory()->create(['title' => 'Jasa Pembukuan Bulanan', 'work_mode' => 'onsite']);

        $this->getJson('/api/v1/jobs?q=Logo')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/jobs?mode=onsite')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_job_listing_can_be_filtered_by_category_slug(): void
    {
        $parent = Category::factory()->create(['slug' => 'desain-kreatif']);
        $child = Category::factory()->child($parent->id)->create(['slug' => 'desain-kreatif-ui']);

        JobPost::factory()->create(['category_id' => $child->id]);
        JobPost::factory()->create();

        $this->getJson('/api/v1/jobs?category=desain-kreatif')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_job_detail_is_returned_and_increments_view_counter(): void
    {
        $job = JobPost::factory()->create(['title' => 'Desain Website', 'views_count' => 0]);

        $response = $this->getJson('/api/v1/jobs/'.$job->slug);

        $response->assertOk()
            ->assertJsonPath('data.title', 'Desain Website')
            ->assertJsonStructure(['data' => ['id', 'title', 'budget', 'spots', 'category', 'city']]);

        $this->assertSame(1, $job->fresh()->views_count);
    }

    public function test_draft_job_is_not_publicly_visible(): void
    {
        $job = JobPost::factory()->draft()->create();

        $this->getJson('/api/v1/jobs/'.$job->slug)->assertNotFound();
    }

    public function test_job_creation_rejects_invalid_work_mode(): void
    {
        $employer = User::factory()->create();
        $category = Category::factory()->create();

        $response = $this->withApiToken($employer)
            ->postJson('/api/v1/jobs', [
                'title' => 'Buat Aplikasi Kasir',
                'description' => 'Butuh developer untuk membuat aplikasi kasir.',
                'category_id' => $category->id,
                'work_mode' => 'remote',
                'budget_min' => 1000000,
                'budget_max' => 2000000,
                'budget_type' => 'fixed',
            ]);

        $response->assertStatus(422)->assertJsonValidationErrors('work_mode');
    }

    public function test_employer_can_create_job_as_draft(): void
    {
        $employer = User::factory()->create();
        $category = Category::factory()->create();

        $response = $this->withApiToken($employer)
            ->postJson('/api/v1/jobs', [
                'title' => 'Buat Aplikasi Kasir',
                'description' => 'Butuh developer untuk membuat aplikasi kasir.',
                'category_id' => $category->id,
                'work_mode' => 'online',
                'budget_min' => 1000000,
                'budget_max' => 2000000,
                'budget_type' => 'fixed',
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', JobStatus::Draft->value);

        $this->assertDatabaseHas('job_posts', [
            'employer_id' => $employer->id,
            'status' => JobStatus::Draft->value,
        ]);
    }

    public function test_employer_can_create_and_publish_job(): void
    {
        $employer = User::factory()->create();
        $category = Category::factory()->create();

        $response = $this->withApiToken($employer)
            ->postJson('/api/v1/jobs', [
                'title' => 'Buat Aplikasi Kasir',
                'description' => 'Butuh developer untuk membuat aplikasi kasir.',
                'category_id' => $category->id,
                'work_mode' => 'online',
                'budget_min' => 1000000,
                'budget_max' => 2000000,
                'budget_type' => 'fixed',
                'spots_total' => 2,
                'publish' => true,
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', JobStatus::Published->value)
            ->assertJsonPath('data.spots.total', 2);

        $this->assertDatabaseHas('job_posts', [
            'employer_id' => $employer->id,
            'status' => JobStatus::Published->value,
        ]);
    }

    public function test_guest_cannot_create_job(): void
    {
        $this->postJson('/api/v1/jobs', [])->assertUnauthorized();
    }

    public function test_owner_can_update_and_publish_own_job(): void
    {
        $employer = User::factory()->create();
        $job = JobPost::factory()->draft()->create(['employer_id' => $employer->id]);

        $this->withApiToken($employer)
            ->patchJson('/api/v1/jobs/'.$job->id, ['title' => 'Judul Baru'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Judul Baru');

        $this->withApiToken($employer)
            ->postJson('/api/v1/jobs/'.$job->id.'/publish')
            ->assertOk()
            ->assertJsonPath('data.status', JobStatus::Published->value);
    }

    public function test_non_owner_cannot_update_job(): void
    {
        $job = JobPost::factory()->create();
        $intruder = User::factory()->create();

        $this->withApiToken($intruder)
            ->patchJson('/api/v1/jobs/'.$job->id, ['title' => 'Dibajak'])
            ->assertForbidden();

        $this->assertDatabaseMissing('job_posts', ['id' => $job->id, 'title' => 'Dibajak']);
    }

    public function test_employer_can_list_own_jobs(): void
    {
        $employer = User::factory()->create();
        $other = User::factory()->create();

        JobPost::factory()->create(['employer_id' => $employer->id]);
        JobPost::factory()->create(['employer_id' => $other->id]);

        $this->withApiToken($employer)
            ->getJson('/api/v1/my/jobs')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }
}
