<?php

namespace Tests\Feature\Api\V1;

use App\Enums\OrderStatus;
use App\Models\JobApplication;
use App\Models\JobPost;
use App\Models\Order;
use App\Models\OrderSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\V1\Concerns\AuthenticatesWithApiToken;
use Tests\TestCase;

class OrderTest extends TestCase
{
    use AuthenticatesWithApiToken;
    use RefreshDatabase;

    public function test_order_listing_is_scoped_to_the_current_user_side(): void
    {
        $worker = User::factory()->create();
        $employer = User::factory()->create();
        $stranger = User::factory()->create();

        $job = JobPost::factory()->create(['employer_id' => $employer->id]);

        Order::factory()->create([
            'job_id' => $job->id,
            'worker_id' => $worker->id,
            'employer_id' => $employer->id,
        ]);

        Order::factory()->create([
            'job_id' => $job->id,
            'worker_id' => $stranger->id,
            'employer_id' => $stranger->id,
        ]);

        $this->withApiToken($worker)
            ->getJson('/api/v1/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->withApiToken($employer)
            ->getJson('/api/v1/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_order_detail_is_only_visible_to_the_two_sides(): void
    {
        $order = Order::factory()->create();
        $intruder = User::factory()->create();

        $this->withApiToken($order->worker)
            ->getJson('/api/v1/orders/'.$order->id)
            ->assertOk()
            ->assertJsonStructure(['data' => ['id', 'status', 'available_actions']]);

        $this->withApiToken($intruder)
            ->getJson('/api/v1/orders/'.$order->id)
            ->assertForbidden();
    }

    public function test_employer_can_pay_and_worker_can_start_the_order(): void
    {
        [$employer, $worker, $order] = $this->makeOrder();

        $this->withApiToken($employer)
            ->postJson('/api/v1/orders/'.$order->id.'/pay')
            ->assertOk()
            ->assertJsonPath('data.status', OrderStatus::Paid->value);

        $this->withApiToken($worker)
            ->postJson('/api/v1/orders/'.$order->id.'/start')
            ->assertOk()
            ->assertJsonPath('data.status', OrderStatus::InProgress->value);
    }

    public function test_invalid_status_transition_is_rejected(): void
    {
        [$employer, $worker, $order] = $this->makeOrder();

        $this->withApiToken($employer)
            ->postJson('/api/v1/orders/'.$order->id.'/approve')
            ->assertStatus(422)
            ->assertJsonPath('errors.status.from_status', OrderStatus::Created->value);
    }

    public function test_worker_cannot_pay_the_order(): void
    {
        [$employer, $worker, $order] = $this->makeOrder();

        $this->withApiToken($worker)
            ->postJson('/api/v1/orders/'.$order->id.'/pay')
            ->assertForbidden();
    }

    public function test_worker_can_submit_proof_and_employer_can_approve(): void
    {
        Storage::fake('local');

        [$employer, $worker, $order] = $this->makeOrder(OrderStatus::InProgress);

        $this->withApiToken($worker)
            ->postJson('/api/v1/orders/'.$order->id.'/submit', [
                'note' => 'Hasil sudah selesai sesuai brief.',
                'file' => UploadedFile::fake()->create('bukti.zip', 120),
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', OrderStatus::Submitted->value);

        $this->assertDatabaseHas('order_submissions', [
            'order_id' => $order->id,
            'worker_id' => $worker->id,
            'revision_number' => 1,
        ]);

        $this->withApiToken($employer)
            ->postJson('/api/v1/orders/'.$order->id.'/approve')
            ->assertOk()
            ->assertJsonPath('data.status', OrderStatus::Completed->value);

        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'to_status' => OrderStatus::Completed->value,
        ]);
    }

    public function test_employer_can_review_submissions(): void
    {
        [$employer, $worker, $order] = $this->makeOrder(OrderStatus::Submitted);

        OrderSubmission::factory()->create([
            'order_id' => $order->id,
            'worker_id' => $worker->id,
        ]);

        $this->withApiToken($employer)
            ->getJson('/api/v1/orders/'.$order->id.'/submissions')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_either_side_can_cancel_an_open_order(): void
    {
        [$employer, $worker, $order] = $this->makeOrder();

        $this->withApiToken($worker)
            ->postJson('/api/v1/orders/'.$order->id.'/cancel', ['reason' => 'Bentrok jadwal.'])
            ->assertOk()
            ->assertJsonPath('data.status', OrderStatus::Cancelled->value);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'cancel_reason' => 'Bentrok jadwal.',
        ]);
    }

    /**
     * @return array{0: User, 1: User, 2: Order}
     */
    private function makeOrder(OrderStatus $status = OrderStatus::Created): array
    {
        $employer = User::factory()->create();
        $worker = User::factory()->create();
        $job = JobPost::factory()->create(['employer_id' => $employer->id]);

        $application = JobApplication::factory()->create([
            'job_id' => $job->id,
            'worker_id' => $worker->id,
        ]);

        $order = Order::factory()->create([
            'job_id' => $job->id,
            'application_id' => $application->id,
            'worker_id' => $worker->id,
            'employer_id' => $employer->id,
            'status' => $status,
        ]);

        return [$employer, $worker, $order];
    }
}
