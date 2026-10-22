<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\V1\Concerns\AuthenticatesWithApiToken;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use AuthenticatesWithApiToken;
    use RefreshDatabase;

    public function test_user_can_register_and_receive_token(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Siti Rahayu',
            'username' => 'siti_rahayu',
            'email' => 'siti@example.test',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
            'phone' => '081234567890',
            'role' => 'worker',
            'headline' => 'Frontend Developer',
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'username', 'email', 'worker_profile']]);

        $this->assertDatabaseHas('users', ['email' => 'siti@example.test', 'username' => 'siti_rahayu']);
        $this->assertDatabaseHas('worker_profiles', ['headline' => 'Frontend Developer']);
        $this->assertCount(1, User::where('email', 'siti@example.test')->first()->tokens);
    }

    public function test_register_creates_employer_profile_when_role_is_employer(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Budi Santoso',
            'username' => 'budi',
            'email' => 'budi@example.test',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
            'role' => 'employer',
            'company_name' => 'PT Maju Bersama',
        ]);

        $response->assertCreated()
            ->assertJsonPath('user.employer_profile.company_name', 'PT Maju Bersama');

        $this->assertDatabaseHas('employer_profiles', ['company_name' => 'PT Maju Bersama']);
    }

    public function test_register_rejects_duplicate_email_and_weak_password(): void
    {
        User::factory()->create(['email' => 'ada@example.test']);

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Ganda',
            'username' => 'ganda',
            'email' => 'ada@example.test',
            'password' => '123',
            'password_confirmation' => '123',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_user_can_login_with_valid_credentials(): void
    {
        $user = User::factory()->create([
            'email' => 'login@example.test',
            'password' => 'rahasia123',
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'login@example.test',
            'password' => 'rahasia123',
        ]);

        $response->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'email']]);

        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_login_fails_with_wrong_password(): void
    {
        User::factory()->create([
            'email' => 'salah@example.test',
            'password' => 'rahasia123',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'salah@example.test',
            'password' => 'password123',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_login_fails_for_inactive_account(): void
    {
        User::factory()->inactive()->create([
            'email' => 'nonaktif@example.test',
            'password' => 'rahasia123',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'nonaktif@example.test',
            'password' => 'rahasia123',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_authenticated_user_can_fetch_profile_with_token(): void
    {
        $user = User::factory()->create();

        $response = $this->withApiToken($user)
            ->getJson('/api/v1/auth/me');

        $response->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.email', $user->email);
    }

    public function test_guest_cannot_access_protected_endpoint(): void
    {
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_protected_endpoint_returns_401_without_json_accept_header(): void
    {
        $this->get('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_logout_revokes_current_token(): void
    {
        $user = User::factory()->create();

        $this->withApiToken($user)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertCount(0, $user->fresh()->tokens);
    }
}
