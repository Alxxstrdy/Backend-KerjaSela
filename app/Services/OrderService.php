<?php

namespace App\Services;

use App\Enums\JobApplicationStatus;
use App\Enums\OrderStatus;
use App\Exceptions\InsufficientJobSpotException;
use App\Exceptions\InvalidOrderTransitionException;
use App\Models\JobApplication;
use App\Models\JobPost;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\OrderSubmission;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use App\Services\WalletService;

class OrderService
{
    public function __construct(protected WalletService $walletService)
    {
    }

    /**
     * Buat order dari lamaran yang diterima dan kunci satu spot pada task.
     */
    public function createFromApplication(JobApplication $application, ?int $agreedPrice = null): Order
    {
        return DB::transaction(function () use ($application, $agreedPrice): Order {
            $job = JobPost::whereKey($application->job_id)->lockForUpdate()->firstOrFail();

            if ($job->spots_filled >= $job->spots_total) {
                throw new InsufficientJobSpotException;
            }

            $price = $agreedPrice ?? $application->offered_price ?? $job->budget_min;

            $order = Order::create([
                'job_id' => $job->id,
                'application_id' => $application->id,
                'worker_id' => $application->worker_id,
                'employer_id' => $job->employer_id,
                'agreed_price' => $price,
                'platform_fee' => (int) round($price * 0.05),
                'status' => OrderStatus::Created,
                'due_at' => $job->deadline_at,
            ]);

            $job->increment('spots_filled');

            $application->update([
                'status' => JobApplicationStatus::Accepted,
                'responded_at' => now(),
            ]);

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'from_status' => null,
                'to_status' => OrderStatus::Created,
                'actor_id' => $job->employer_id,
                'note' => 'Order dibuat dari lamaran yang diterima.',
            ]);

            $this->notify(
                $application->worker_id,
                'order',
                'Lamaran kamu diterima',
                'Pemberi kerja menerima lamaranmu untuk task "'.$job->title.'".',
                ['order_id' => $order->id, 'job_id' => $job->id],
            );

            return $order;
        });
    }

    /**
     * Pindahkan status order dengan memvalidasi transisi yang diizinkan.
     */
    public function transition(Order $order, OrderStatus $target, User $actor, ?string $note = null): Order
    {
        return DB::transaction(function () use ($order, $target, $actor, $note): Order {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $current = $locked->status;

            if (! $current->canTransitionTo($target)) {
                throw new InvalidOrderTransitionException($current, $target);
            }

            $attributes = ['status' => $target];

            match ($target) {
                OrderStatus::Paid => $attributes['paid_at'] = now(),
                OrderStatus::InProgress => $attributes['started_at'] = now(),
                OrderStatus::Submitted => $attributes['submitted_at'] = now(),
                OrderStatus::Completed => $attributes['completed_at'] = now(),
                OrderStatus::Cancelled => $attributes['cancelled_at'] = now(),
                default => null,
            };

            if ($target === OrderStatus::Cancelled) {
                $attributes['cancel_reason'] = $note;
            }

            $locked->update($attributes);

            OrderStatusHistory::create([
                'order_id' => $locked->id,
                'from_status' => $current,
                'to_status' => $target,
                'actor_id' => $actor->id,
                'note' => $note,
            ]);

            if ($target === OrderStatus::Completed && $current !== OrderStatus::Completed) {
                $locked->loadMissing('job');
                try {
                    if (! $this->walletService->hasOrderCredit($locked->id)) {
                        $amountToWorker = max(0, (int) $locked->agreed_price - (int) $locked->platform_fee);
                        $this->walletService->creditForOrder(
                            $locked->worker_id,
                            $locked->id,
                            $amountToWorker,
                            'Pendapatan dari order #'.$locked->id.' - '.$locked->job->title,
                            ['order_id' => $locked->id, 'agreed_price' => $locked->agreed_price, 'platform_fee' => $locked->platform_fee],
                        );
                        $this->notify(
                            $locked->worker_id,
                            'order',
                            'Dana masuk ke dompet',
                            'Dana Rp'.number_format($amountToWorker, 0, ',', '.').' masuk ke dompet kamu dari order #'.$locked->id.'.',
                            ['order_id' => $locked->id, 'type' => 'wallet_credit'],
                        );
                    }
                } catch (\Throwable $e) {
                    // Jangan gagalkan approve jika kredit dompet gagal; log bisa ditambah nanti
                }
            }

            $this->notifyCounterparty($locked, $target, $actor);

            return $locked->fresh();
        });
    }

    /**
     * Simpan bukti hasil kerja dari pekerja.
     */
    public function submit(Order $order, User $worker, UploadedFile $file, ?string $note = null): OrderSubmission
    {
        $path = $file->store('order-submissions/'.$order->id, 'local');

        $revisionNumber = (int) $order->submissions()->max('revision_number') + 1;

        return $order->submissions()->create([
            'worker_id' => $worker->id,
            'note' => $note,
            'path' => $path,
            'file_name' => $file->getClientOriginalName(),
            'mime' => $file->getMimeType(),
            'size' => $file->getSize(),
            'revision_number' => $revisionNumber,
        ]);
    }

    /**
     * @return array<int, string>
     */
    public function allowedActions(Order $order, User $user): array
    {
        $actions = [];

        if ($order->worker_id === $user->id) {
            if ($order->status->canTransitionTo(OrderStatus::InProgress)) {
                $actions[] = 'start';
            }

            if ($order->status->canTransitionTo(OrderStatus::Submitted)) {
                $actions[] = 'submit';
            }
        }

        if ($order->employer_id === $user->id) {
            if ($order->status->canTransitionTo(OrderStatus::Paid)) {
                $actions[] = 'pay';
            }

            if ($order->status->canTransitionTo(OrderStatus::Completed)) {
                $actions[] = 'approve';
            }
        }

        if ($order->status->canTransitionTo(OrderStatus::Cancelled)) {
            $actions[] = 'cancel';
        }

        return $actions;
    }

    private function notifyCounterparty(Order $order, OrderStatus $to, User $actor): void
    {
        $recipientId = $order->worker_id === $actor->id ? $order->employer_id : $order->worker_id;

        match ($to) {
            OrderStatus::Paid => $this->notify(
                $recipientId,
                'payment',
                'Pembayaran task diterima',
                'Pembayaran untuk order #'.$order->id.' sudah dikonfirmasi.',
                ['order_id' => $order->id],
            ),
            OrderStatus::InProgress => $this->notify(
                $recipientId,
                'order',
                'Pekerjaan dimulai',
                'Pekerja sudah mulai mengerjakan task "'.$order->job->title.'".',
                ['order_id' => $order->id],
            ),
            OrderStatus::Submitted => $this->notify(
                $recipientId,
                'order',
                'Bukti hasil dikirim',
                'Bukti pengerjaan untuk task "'.$order->job->title.'" sudah dikirim, mohon ditinjau.',
                ['order_id' => $order->id],
            ),
            OrderStatus::Completed => $this->notify(
                $recipientId,
                'order',
                'Task selesai disetujui',
                'Pekerjaan untuk task "'.$order->job->title.'" telah disetujui dan diselesaikan.',
                ['order_id' => $order->id],
            ),
            OrderStatus::Cancelled => $this->notify(
                $recipientId,
                'order',
                'Order dibatalkan',
                'Order #'.$order->id.' dibatalkan oleh '.$actor->name.'.',
                ['order_id' => $order->id],
            ),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function notify(int $userId, string $type, string $title, string $body, array $data = []): void
    {
        Notification::create([
            'user_id' => $userId,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'data' => $data,
        ]);
    }
}
