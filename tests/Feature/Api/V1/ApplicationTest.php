<?php

namespace Tests\Feature\Api\V1;

use App\Enums\JobApplicationStatus;
use App\Models\City;
use App\Models\JobApplication;
use App\Models\JobPost;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\V1\Concerns\AuthenticatesWithApiToken;
use Tests\TestCase;

class ApplicationTest extends TestCase
{
    use AuthenticatesWithApiToken;
    use RefreshDatabase;

    private function completeWorker(): User
    {
        $worker = User::factory()->create(['avatar_path' => 'avatars/test-avatar.png']);
        $city = City::factory()->create();

        Profile::factory()->create([
            'user_id' => $worker->id,
            'city_id' => $city->id,
        ]);

        return $worker;
    }

    public function test_worker_can_apply_to_published_job(): void
    {
        $worker = $this->completeWorker();
        $job = JobPost::factory()->create();

        $response = $this->withApiToken($worker)
            ->postJson('/api/v1/jobs/'.$job->id.'/applications', [
                'message' => 'Saya relevan dengan pengalaman desain 5 tahun.',
                'offered_price' => 1500000,
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', JobApplicationStatus::Pending->value);

        $this->assertDatabaseHas('job_applications', [
            'job_id' => $job->id,
            'worker_id' => $worker->id,
            'status' => JobApplicationStatus::Pending->value,
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $job->employer_id,
            'type' => 'application',
        ]);
    }

    public function test_incomplete_profile_worker_is_asked_to_complete_profile(): void
    {
        $worker = User::factory()->create(['avatar_path' => null]);
        $job = JobPost::factory()->create();

        $response = $this->withApiToken($worker)
            ->postJson('/api/v1/jobs/'.$job->id.'/applications', []);

        $response->assertStatus(422)
            ->assertJsonPath('missing_profile', ['Foto profil', 'Lokasi domisili']);

        $this->assertDatabaseMissing('job_applications', [
            'job_id' => $job->id,
            'worker_id' => $worker->id,
        ]);
    }

    public function test_worker_cannot_apply_twice_to_same_job(): void
    {
        $worker = $this->completeWorker();
        $job = JobPost::factory()->create();

        JobApplication::factory()->create(['job_id' => $job->id, 'worker_id' => $worker->id]);

        $this->withApiToken($worker)
            ->postJson('/api/v1/jobs/'.$job->id.'/applications', [])
            ->assertStatus(422);
    }

    public function test_employer_cannot_apply_to_own_job(): void
    {
        $employer = User::factory()->create();
        $job = JobPost::factory()->create(['employer_id' => $employer->id]);

        $this->withApiToken($employer)
            ->postJson('/api/v1/jobs/'.$job->id.'/applications', [])
            ->assertStatus(422);
    }

    public function test_worker_can_list_own_applications(): void
    {
        $worker = User::factory()->create();
        $other = User::factory()->create();

        JobApplication::factory()->create(['worker_id' => $worker->id]);
        JobApplication::factory()->create(['worker_id' => $other->id]);

        $this->withApiToken($worker)
            ->getJson('/api/v1/my/applications')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_employer_can_list_incoming_applications(): void
    {
        $employer = User::factory()->create();
        $job = JobPost::factory()->create(['employer_id' => $employer->id]);

        JobApplication::factory()->create(['job_id' => $job->id]);

        $this->withApiToken($employer)
            ->getJson('/api/v1/jobs/'.$job->id.'/applications')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_non_owner_cannot_list_incoming_applications(): void
    {
        $job = JobPost::factory()->create();
        $intruder = User::factory()->create();

        $this->withApiToken($intruder)
            ->getJson('/api/v1/jobs/'.$job->id.'/applications')
            ->assertForbidden();
    }

    public function test_accepting_application_creates_order_and_locks_one_spot(): void
    {
        $employer = User::factory()->create();
        $worker = User::factory()->create();
        $job = JobPost::factory()->create([
            'employer_id' => $employer->id,
            'spots_total' => 1,
            'spots_filled' => 0,
        ]);

        $application = JobApplication::factory()->create([
            'job_id' => $job->id,
            'worker_id' => $worker->id,
            'offered_price' => 1200000,
        ]);

        $response = $this->withApiToken($employer)
            ->postJson('/api/v1/applications/'.$application->id.'/accept');

        $response->assertCreated();

        $this->assertDatabaseHas('job_applications', [
            'id' => $application->id,
            'status' => JobApplicationStatus::Accepted->value,
        ]);

        $this->assertDatabaseHas('orders', [
            'job_id' => $job->id,
            'worker_id' => $worker->id,
            'employer_id' => $employer->id,
            'agreed_price' => 1200000,
        ]);

        $this->assertSame(1, $job->fresh()->spots_filled);
    }

    public function test_accepting_application_fails_when_quota_is_full(): void
    {
        $employer = User::factory()->create();
        $job = JobPost::factory()->create([
            'employer_id' => $employer->id,
            'spots_total' => 1,
            'spots_filled' => 1,
        ]);

        $application = JobApplication::factory()->create(['job_id' => $job->id]);

        $this->withApiToken($employer)
            ->postJson('/api/v1/applications/'.$application->id.'/accept')
            ->assertStatus(422);
    }

    public function test_non_owner_cannot_accept_application(): void
    {
        $application = JobApplication::factory()->create();
        $intruder = User::factory()->create();

        $this->withApiToken($intruder)
            ->postJson('/api/v1/applications/'.$application->id.'/accept')
            ->assertForbidden();
    }

    public function test_employer_can_reject_application(): void
    {
        $employer = User::factory()->create();
        $job = JobPost::factory()->create(['employer_id' => $employer->id]);
        $application = JobApplication::factory()->create(['job_id' => $job->id]);

        $this->withApiToken($employer)
            ->postJson('/api/v1/applications/'.$application->id.'/reject')
            ->assertOk()
            ->assertJsonPath('data.status', JobApplicationStatus::Rejected->value);

        $this->assertDatabaseHas('job_applications', [
            'id' => $application->id,
            'status' => JobApplicationStatus::Rejected->value,
        ]);
    }
}
