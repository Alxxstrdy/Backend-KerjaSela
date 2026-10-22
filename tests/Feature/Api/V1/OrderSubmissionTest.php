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

class OrderSubmissionTest extends TestCase
{
    use AuthenticatesWithApiToken;
    use RefreshDatabase;

    public function test_submission_exposes_signed_file_urls(): void
    {
        Storage::fake('local');

        [$employer, $worker, $order] = $this->makeOrder(OrderStatus::InProgress);

        $this->withApiToken($worker)
            ->postJson('/api/v1/orders/'.$order->id.'/submit', [
                'note' => 'Hasil pekerjaan sudah selesai.',
                'file' => UploadedFile::fake()->create('desain-final.png', 64, 'image/png'),
            ])
            ->assertCreated()
            ->assertJsonPath('submission.file_name', 'desain-final.png')
            ->assertJsonPath('submission.revision_number', 1);

        $this->withApiToken($employer)
            ->getJson('/api/v1/orders/'.$order->id.'/submissions')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [['id', 'file_name', 'url', 'download_url', 'mime', 'size']],
            ]);
    }

    public function test_signed_file_url_can_be_opened_without_authorization_header(): void
    {
        Storage::fake('local');

        [$employer, $worker, $order] = $this->makeOrder(OrderStatus::InProgress);

        $response = $this->withApiToken($worker)
            ->postJson('/api/v1/orders/'.$order->id.'/submit', [
                'file' => UploadedFile::fake()->create('bukti.png', 64, 'image/png'),
            ])
            ->assertCreated();

        $submission = OrderSubmission::query()->firstOrFail();

        $this->flushHeaders();

        $file = $this->get($response->json('submission.url'))->assertOk();

        $this->assertSame('image/png', $file->headers->get('Content-Type'));
        $this->assertStringContainsString('inline', $file->headers->get('Content-Disposition'));
        $this->assertSame(Storage::disk('local')->get($submission->path), $file->streamedContent());
    }

    public function test_download_url_uses_attachment_disposition(): void
    {
        Storage::fake('local');

        [, $worker, $order] = $this->makeOrder(OrderStatus::InProgress);

        $response = $this->withApiToken($worker)
            ->postJson('/api/v1/orders/'.$order->id.'/submit', [
                'file' => UploadedFile::fake()->create('laporan.pdf', 32, 'application/pdf'),
            ])
            ->assertCreated();

        $this->flushHeaders();

        $file = $this->get($response->json('submission.download_url'))->assertOk();

        $this->assertStringContainsString('attachment', $file->headers->get('Content-Disposition'));
        $this->assertStringContainsString('laporan.pdf', $file->headers->get('Content-Disposition'));
    }

    public function test_file_url_with_tampered_signature_is_rejected(): void
    {
        Storage::fake('local');

        [, $worker, $order] = $this->makeOrder(OrderStatus::InProgress);

        $response = $this->withApiToken($worker)
            ->postJson('/api/v1/orders/'.$order->id.'/submit', [
                'file' => UploadedFile::fake()->create('bukti.png', 16, 'image/png'),
            ])
            ->assertCreated();

        $tampered = preg_replace('/signature=[^&]+/', 'signature=palsu', $response->json('submission.url'));

        $this->flushHeaders();

        $this->get($tampered)->assertForbidden();
    }

    public function test_file_url_expires_after_one_hour(): void
    {
        Storage::fake('local');

        [, $worker, $order] = $this->makeOrder(OrderStatus::InProgress);

        $response = $this->withApiToken($worker)
            ->postJson('/api/v1/orders/'.$order->id.'/submit', [
                'file' => UploadedFile::fake()->create('bukti.png', 16, 'image/png'),
            ])
            ->assertCreated();

        $this->flushHeaders();

        $this->travel(61)->minutes();

        $this->get($response->json('submission.url'))->assertForbidden();
    }

    public function test_missing_file_returns_not_found(): void
    {
        [$employer, $worker, $order] = $this->makeOrder(OrderStatus::Submitted);

        OrderSubmission::factory()->create([
            'order_id' => $order->id,
            'worker_id' => $worker->id,
            'path' => 'order-submissions/'.$order->id.'/tidak-ada.png',
        ]);

        $response = $this->withApiToken($employer)
            ->getJson('/api/v1/orders/'.$order->id.'/submissions')
            ->assertOk();

        $this->flushHeaders();

        $this->get($response->json('data.0.url'))->assertNotFound();
    }

    public function test_forwarded_proto_header_is_used_for_signed_urls(): void
    {
        [$employer, $worker, $order] = $this->makeOrder(OrderStatus::Submitted);

        OrderSubmission::factory()->create([
            'order_id' => $order->id,
            'worker_id' => $worker->id,
        ]);

        $response = $this->withApiToken($employer)
            ->withHeader('X-Forwarded-Proto', 'https')
            ->getJson('/api/v1/orders/'.$order->id.'/submissions')
            ->assertOk();

        $this->assertStringStartsWith('https://', $response->json('data.0.url'));
        $this->assertStringStartsWith('https://', $response->json('data.0.download_url'));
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
