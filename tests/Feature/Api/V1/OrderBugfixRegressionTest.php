<?php

namespace Tests\Feature\Api\V1;

use App\Enums\OrderStatus;
use App\Models\JobApplication;
use App\Models\JobPost;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\V1\Concerns\AuthenticatesWithApiToken;
use Tests\TestCase;

/**
 * Regression tests untuk role-based actions, revisi eksplisit, dan file
 * submission. Memakai DatabaseTransactions agar database lokal tidak dihapus.
 */
class OrderBugfixRegressionTest extends TestCase
{
    use AuthenticatesWithApiToken;
    use DatabaseTransactions;

    public function test_available_actions_are_scoped_by_role_and_status(): void
    {
        [$employer, $worker, $order] = $this->makeOrder(OrderStatus::Paid);

        $workerActions = $this->withApiToken($worker)
            ->getJson('/api/v1/orders/'.$order->id)
            ->assertOk()
            ->json('data.available_actions');
        $this->assertContains('start', $workerActions);
        $this->assertNotContains('request_revision', $workerActions);

        $employerResponse = $this->withApiToken($employer)
            ->getJson('/api/v1/orders/'.$order->id)
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');
        $employerActions = $employerResponse->json('data.available_actions');
        $this->assertNotContains('start', $employerActions);

        $submitted = Order::factory()->create([
            'job_id' => $order->job_id,
            'application_id' => $order->application_id,
            'worker_id' => $worker->id,
            'employer_id' => $employer->id,
            'status' => OrderStatus::Submitted,
        ]);

        $employerActions = $this->withApiToken($employer)
            ->getJson('/api/v1/orders/'.$submitted->id)
            ->json('data.available_actions');
        $this->assertContains('approve', $employerActions);
        $this->assertContains('request_revision', $employerActions);
        $this->assertNotContains('start', $employerActions);

        $workerActions = $this->withApiToken($worker)
            ->getJson('/api/v1/orders/'.$submitted->id)
            ->json('data.available_actions');
        $this->assertNotContains('start', $workerActions);
        $this->assertNotContains('submit', $workerActions);
        $this->assertNotContains('request_revision', $workerActions);
    }

    public function test_employer_cannot_reuse_start_endpoint_as_revision(): void
    {
        [, , $order] = $this->makeOrder(OrderStatus::Submitted);
        $employer = User::findOrFail($order->employer_id);

        $this->withApiToken($employer)
            ->postJson('/api/v1/orders/'.$order->id.'/start')
            ->assertForbidden();

        $this->assertSame(OrderStatus::Submitted, $order->fresh()->status);
    }

    public function test_revision_requires_trimmed_nonblank_note(): void
    {
        [, , $order] = $this->makeOrder(OrderStatus::Submitted);
        $employer = User::findOrFail($order->employer_id);

        $this->withApiToken($employer)
            ->postJson('/api/v1/orders/'.$order->id.'/request-revision', ['note' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('note');

        $this->withApiToken($employer)
            ->postJson('/api/v1/orders/'.$order->id.'/request-revision', ['note' => 'abc'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('note');

        $this->assertSame(OrderStatus::Submitted, $order->fresh()->status);
    }

    public function test_worker_cannot_request_revision(): void
    {
        [, $worker, $order] = $this->makeOrder(OrderStatus::Submitted);

        $this->withApiToken($worker)
            ->postJson('/api/v1/orders/'.$order->id.'/request-revision', ['note' => 'Tolong perbaiki hasilnya.'])
            ->assertForbidden();
    }

    public function test_revision_keeps_history_and_allows_worker_to_resubmit(): void
    {
        Storage::fake('local');

        [$employer, $worker, $order] = $this->makeOrder(OrderStatus::Submitted);
        $old = OrderSubmission::factory()->create([
            'order_id' => $order->id,
            'worker_id' => $worker->id,
            'file_name' => 'versi-pertama.png',
            'revision_number' => 1,
        ]);

        Notification::query()->delete();

        $this->withApiToken($employer)
            ->postJson('/api/v1/orders/'.$order->id.'/request-revision', [
                'note' => '  Halaman 2 belum terbaca, tolong unggah ulang.  ',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', OrderStatus::InProgress->value);

        $this->assertSame(OrderStatus::InProgress, $order->fresh()->status);

        $history = $order->statusHistories()->latest('id')->firstOrFail();
        $this->assertSame(OrderStatus::InProgress, $history->to_status);
        $this->assertSame('Halaman 2 belum terbaca, tolong unggah ulang.', $history->note);

        $notification = Notification::query()->where('user_id', $worker->id)->latest('id')->firstOrFail();
        $this->assertSame('revision_requested', $notification->data['type'] ?? null);
        $this->assertSame('Halaman 2 belum terbaca, tolong unggah ulang.', $notification->data['note'] ?? null);

        $this->withApiToken($worker)
            ->postJson('/api/v1/orders/'.$order->id.'/submit', [
                'note' => 'Versi revisi sudah diunggah.',
                'file' => UploadedFile::fake()->create('versi-revisi.png', 32, 'image/png'),
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', OrderStatus::Submitted->value)
            ->assertJsonPath('submission.revision_number', 2);

        $this->assertSame(2, $order->submissions()->count());
        $this->assertTrue($order->submissions()->whereKey($old->id)->exists());
    }

    public function test_image_submission_can_be_previewed_and_downloaded_as_binary(): void
    {
        Storage::fake('local');

        [, $worker, $order] = $this->makeOrder(OrderStatus::InProgress);

        $response = $this->withApiToken($worker)
            ->postJson('/api/v1/orders/'.$order->id.'/submit', [
                'file' => UploadedFile::fake()->create('foto-pekerjaan.png', 64, 'image/png'),
            ])
            ->assertCreated();

        $submission = OrderSubmission::findOrFail($response->json('submission.id'));
        $this->flushHeaders();

        $preview = $this->get($response->json('submission.url'))->assertOk();
        $this->assertSame('image/png', $preview->headers->get('Content-Type'));
        $this->assertStringContainsString('inline', $preview->headers->get('Content-Disposition'));
        $this->assertStringContainsString('foto-pekerjaan.png', $preview->headers->get('Content-Disposition'));
        $this->assertSame((string) Storage::disk('local')->size($submission->path), (string) $preview->headers->get('Content-Length'));
        $this->assertSame('nosniff', $preview->headers->get('X-Content-Type-Options'));
        $this->assertSame('no-referrer', $preview->headers->get('Referrer-Policy'));
        $this->assertSame(Storage::disk('local')->get($submission->path), $preview->streamedContent());

        $download = $this->get($response->json('submission.download_url'))->assertOk();
        $this->assertStringContainsString('attachment', $download->headers->get('Content-Disposition'));
        $this->assertStringContainsString('foto-pekerjaan.png', $download->headers->get('Content-Disposition'));
    }

    public function test_pdf_submission_keeps_filename_and_mime(): void
    {
        Storage::fake('local');

        [, $worker, $order] = $this->makeOrder(OrderStatus::InProgress);

        $response = $this->withApiToken($worker)
            ->postJson('/api/v1/orders/'.$order->id.'/submit', [
                'file' => UploadedFile::fake()->create('laporan-akhir.pdf', 48, 'application/pdf'),
            ])
            ->assertCreated();

        $this->flushHeaders();

        $download = $this->get($response->json('submission.download_url'))->assertOk();
        $this->assertSame('application/pdf', $download->headers->get('Content-Type'));
        $this->assertStringContainsString('laporan-akhir.pdf', $download->headers->get('Content-Disposition'));
    }

    public function test_other_file_types_are_accepted(): void
    {
        Storage::fake('local');

        [, $worker, $order] = $this->makeOrder(OrderStatus::InProgress);

        $this->withApiToken($worker)
            ->postJson('/api/v1/orders/'.$order->id.'/submit', [
                'file' => UploadedFile::fake()->create('arsip.zip', 24, 'application/zip'),
            ])
            ->assertCreated()
            ->assertJsonPath('submission.file_name', 'arsip.zip')
            ->assertJsonPath('submission.mime', 'application/zip');
    }

    public function test_expired_signature_and_unauthorized_user_are_rejected(): void
    {
        Storage::fake('local');

        [, $worker, $order] = $this->makeOrder(OrderStatus::InProgress);

        $response = $this->withApiToken($worker)
            ->postJson('/api/v1/orders/'.$order->id.'/submit', [
                'file' => UploadedFile::fake()->create('bukti.png', 16, 'image/png'),
            ])
            ->assertCreated();

        $url = $response->json('submission.url');
        $stranger = User::factory()->create();

        $this->flushHeaders();
        $this->get($url)->assertOk();

        $this->withApiToken($stranger)->get($url)->assertForbidden();

        $tampered = preg_replace('/signature=[^&]+/', 'signature=palsu', $url);
        $this->flushHeaders();
        $this->get($tampered)->assertForbidden();

        $this->flushHeaders();
        $this->travel(61)->minutes();
        $this->get($url)->assertForbidden();
        $this->travelBack();
    }

    public function test_missing_file_returns_not_found(): void
    {
        Storage::fake('local');

        [, $worker, $order] = $this->makeOrder(OrderStatus::InProgress);

        $response = $this->withApiToken($worker)
            ->postJson('/api/v1/orders/'.$order->id.'/submit', [
                'file' => UploadedFile::fake()->create('bukti.png', 16, 'image/png'),
            ])
            ->assertCreated();

        $submission = OrderSubmission::findOrFail($response->json('submission.id'));
        Storage::disk('local')->delete($submission->path);

        $this->flushHeaders();

        $this->get($response->json('submission.url'))->assertNotFound();
    }

    public function test_invalid_signature_returns_json_instead_of_file(): void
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

        $error = $this->get($tampered)->assertForbidden();
        $this->assertStringContainsString('application/json', (string) $error->headers->get('Content-Type'));
        $this->assertIsString($error->json('message'));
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
