<?php

namespace App\Services;

use App\Enums\JobApplicationStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Exceptions\InsufficientJobSpotException;
use App\Exceptions\InvalidOrderTransitionException;
use App\Exceptions\PaymentException;
use App\Models\JobApplication;
use App\Models\JobPost;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\OrderSubmission;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\RefundProof;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use App\Services\WalletService;

class OrderService
{
    public function __construct(
        protected WalletService $walletService,
        protected FeeService $feeService,
    ) {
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

            $price = (int) ($agreedPrice ?? $application->offered_price ?? $job->budget_min);

            try {
                $breakdown = $this->feeService->breakdownFor($price);
            } catch (\InvalidArgumentException $e) {
                throw new PaymentException($e->getMessage(), 422);
            }

            $order = Order::create([
                'job_id' => $job->id,
                'application_id' => $application->id,
                'worker_id' => $application->worker_id,
                'employer_id' => $job->employer_id,
                'agreed_price' => $breakdown['job_price'],
                'platform_fee' => $breakdown['platform_fee'],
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
            // Urutan kunci: payment lalu order untuk pembatalan, sama seperti
            // webhook saat akan menandai payment lunas/refund. Ini mencegah
            // cancel dan webhook saling mengunci atau lolos satu sama lain.
            $lockedPayments = [];

            if ($target === OrderStatus::Cancelled) {
                $lockedPayments = Payment::query()
                    ->where('order_id', $order->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->all();
            }

            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $current = $locked->status;

            if ($target === OrderStatus::Cancelled) {
                $this->ensureCancellable($locked, $lockedPayments);
            }

            if ($target === OrderStatus::InProgress && $this->hasBlockedRefund($locked)) {
                throw new PaymentException(
                    'Refund sedang diproses atau sudah dikonfirmasi. Pekerjaan tidak boleh dimulai.',
                    409,
                    ['order_status' => $current->value],
                );
            }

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
                        // Tasker menerima 100% harga pekerjaan. Fee Rp2.000
                        // sudah dibebankan ke Client dan tidak pernah masuk
                        // ke wallet Tasker.
                        $amountToWorker = $this->feeService->taskerEntitlementForOrder($locked);

                        if ($amountToWorker <= 0) {
                            throw new PaymentException('Hak Tasker tidak valid untuk order ini.', 422);
                        }

                        $this->walletService->creditForOrder(
                            $locked->worker_id,
                            $locked->id,
                            $amountToWorker,
                            'Pendapatan dari order #'.$locked->id.' - '.$locked->job->title,
                            [
                                'order_id' => $locked->id,
                                'job_price' => (int) $locked->agreed_price,
                                'platform_fee' => (int) $locked->platform_fee,
                                'tasker_entitlement' => $amountToWorker,
                                'platform_fee_payer' => 'client',
                            ],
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
                    report($e);
                    throw $e;
                }
            }

            $this->notifyCounterparty($locked, $target, $actor, $note);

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
     * Preflight lengkap sebelum RefundService memanggil gateway.
     *
     * Mengembalikan payment yang akan direfund, atau null untuk pembatalan
     * unpaid. Method ini memeriksa SEMUA payment order, bukan hanya kandidat,
     * supaya kondisi tidak konsisten tidak baru terdeteksi setelah efek
     * samping eksternal terjadi.
     *
     * @param  array<int, Payment>  $payments
     */
    public function preflightCancellation(Order $order, User $actor, array $payments): ?Payment
    {
        if ((int) $actor->id !== (int) $order->employer_id) {
            throw new PaymentException('Hanya Client pemilik order yang berhak membatalkan.', 403);
        }

        $this->assertPreWorkState($order);

        $groups = $this->groupPayments($payments);

        if ($order->status === OrderStatus::Created) {
            if ($groups['paid'] !== [] || $groups['refund_pending'] !== [] || $groups['pending'] !== []) {
                throw new PaymentException(
                    'Order belum lunas tetapi masih memiliki pembayaran aktif. Selesaikan atau refundkan transaksi terlebih dahulu.',
                    409,
                    ['order_status' => $order->status->value],
                );
            }

            return null;
        }

        if ($groups['pending'] !== []) {
            throw new PaymentException(
                'Masih ada pembayaran yang menunggu konfirmasi. Refund tidak dapat diproses.',
                409,
                ['payment_status' => PaymentStatus::Pending->value],
            );
        }

        $activeCount = count($groups['paid']) + count($groups['refund_pending']);

        if ($activeCount === 0) {
            throw new PaymentException(
                'Tidak ada payment yang eligible untuk refund pada order lunas ini.',
                409,
                ['order_status' => $order->status->value],
            );
        }

        if ($activeCount > 1 || $groups['refunded'] !== []) {
            throw new PaymentException(
                'Order memiliki beberapa payment aktif/terrefund. Refund eksternal tidak dapat dikonfirmasi secara lokal dengan aman.',
                409,
                ['active_payments' => $activeCount],
            );
        }

        /** @var Payment $target */
        $target = $groups['paid'][0] ?? $groups['refund_pending'][0];
        $this->assertPaymentEligibleForRefund($target);

        return $target;
    }

    /**
     * Gate untuk transisi Paid → Cancelled setelah refund terverifikasi.
     * Tidak memeriksa actor karena policy/controller sudah melakukannya dan
     * RefundService sudah menyimpan actor pada klaim.
     *
     * @param  array<int, Payment>  $payments
     */
    private function ensureCancellable(Order $order, array $payments): void
    {
        $this->assertPreWorkState($order);

        $hasRefunded = false;

        foreach ($payments as $payment) {
            if ($order->status === OrderStatus::Paid) {
                // Paid hanya boleh dibatalkan setelah refund terverifikasi.
                if ($payment->status === PaymentStatus::Paid) {
                    throw new PaymentException(
                        'Refund belum dikonfirmasi. Order lunas tidak boleh dibatalkan.',
                        409,
                        ['payment_status' => $payment->status->value],
                    );
                }

                if ($payment->status === PaymentStatus::RefundPending) {
                    throw new PaymentException(
                        'Refund masih diproses. Status order belum diubah sampai gateway mengonfirmasi.',
                        409,
                        ['payment_status' => $payment->status->value],
                    );
                }

                $hasRefunded = $hasRefunded || $payment->status === PaymentStatus::Refunded;
                continue;
            }

            // Order created: tidak boleh ada transaksi aktif/lunas yang
            // menunggu keputusan refund.
            if (in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Paid, PaymentStatus::RefundPending], true)) {
                throw new PaymentException(
                    'Pembayaran masih aktif. Selesaikan atau refundkan transaksi terlebih dahulu.',
                    409,
                    ['payment_status' => $payment->status->value],
                );
            }
        }

        if ($order->status === OrderStatus::Paid && ! $hasRefunded) {
            throw new PaymentException(
                'Tidak ada bukti refund terverifikasi untuk order lunas ini.',
                409,
                ['order_status' => $order->status->value],
            );
        }
    }

    private function assertPreWorkState(Order $order): void
    {
        if ($order->started_at !== null) {
            throw new PaymentException(
                'Tasker sudah mulai bekerja. Pembatalan dengan refund penuh tidak tersedia.',
                409,
                ['order_status' => $order->status->value],
            );
        }

        if (! in_array($order->status, [OrderStatus::Created, OrderStatus::Paid], true)) {
            throw new PaymentException(
                'Order tidak lagi berada sebelum tahap pengerjaan.',
                409,
                ['order_status' => $order->status->value],
            );
        }
    }

    private function assertPaymentEligibleForRefund(Payment $payment): void
    {
        if ($payment->gateway !== PaymentGateway::Midtrans) {
            throw new PaymentException('Payment ini tidak diproses oleh gateway yang mendukung refund otomatis.', 409, [
                'gateway' => $payment->gateway->value,
            ]);
        }

        if ((int) $payment->amount <= 0) {
            throw new PaymentException('Nominal pembayaran tidak valid untuk refund.', 422);
        }

        $refund = RefundProof::snapshot($payment);

        if (($refund['status'] ?? null) === 'confirmed' && $payment->status !== PaymentStatus::Refunded) {
            throw new PaymentException(
                'Refund sudah dikonfirmasi. Tidak ada permintaan baru yang dibuat.',
                409,
            );
        }

        if (RefundProof::hasStoredKey($payment) && RefundProof::snapshotKey($payment) === '') {
            throw new PaymentException('Snapshot refund memiliki refund_key kosong.', 422);
        }

        if (isset($refund['amount']) && ! RefundProof::moneyEquals($refund['amount'], (int) $payment->amount)) {
            throw new PaymentException('Snapshot refund tidak sesuai dengan total pembayaran.', 409);
        }
    }

    /**
     * @param  array<int, Payment>  $payments
     * @return array{paid: array<int, Payment>, refund_pending: array<int, Payment>, pending: array<int, Payment>, refunded: array<int, Payment>, other: array<int, Payment>}
     */
    private function groupPayments(array $payments): array
    {
        $groups = [
            'paid' => [],
            'refund_pending' => [],
            'pending' => [],
            'refunded' => [],
            'other' => [],
        ];

        foreach ($payments as $payment) {
            $bucket = match ($payment->status) {
                PaymentStatus::Paid => 'paid',
                PaymentStatus::RefundPending => 'refund_pending',
                PaymentStatus::Pending => 'pending',
                PaymentStatus::Refunded => 'refunded',
                default => 'other',
            };

            $groups[$bucket][] = $payment;
        }

        return $groups;
    }

    private function hasBlockedRefund(Order $order): bool
    {
        return $order->payments()
            ->whereIn('status', [PaymentStatus::RefundPending, PaymentStatus::Refunded])
            ->exists();
    }

    /**
     * @return array<int, string>
     */
    public function allowedActions(Order $order, User $user): array
    {
        $actions = [];
        $refundBlocked = $this->hasBlockedRefund($order);

        if ($order->worker_id === $user->id) {
            if ($order->status === OrderStatus::Paid && ! $refundBlocked) {
                $actions[] = 'start';
            }

            if ($order->status === OrderStatus::InProgress) {
                $actions[] = 'submit';
            }
        }

        if ($order->employer_id === $user->id) {
            if ($order->status->canTransitionTo(OrderStatus::Paid) && ! $refundBlocked) {
                $actions[] = 'pay';
            }

            if ($order->status === OrderStatus::Submitted) {
                $actions[] = 'approve';
                $actions[] = 'request_revision';
            }

            // Tetap tersedia saat refund_pending agar Client bisa retry.
            if ($order->status->canTransitionTo(OrderStatus::Cancelled) && $order->started_at === null) {
                $actions[] = 'cancel';
            }
        }

        return array_values(array_unique($actions));
    }

    private function notifyCounterparty(Order $order, OrderStatus $to, User $actor, ?string $note = null): void
    {
        $recipientId = $order->worker_id === $actor->id ? $order->employer_id : $order->worker_id;
        $isRevision = $to === OrderStatus::InProgress && $note !== null;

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
                $isRevision ? 'Ada revisi dari pemberi kerja' : 'Pekerjaan dimulai',
                $isRevision
                    ? 'Pemberi kerja meminta revisi untuk task "'.$order->job->title.'". Catatan: '.\Illuminate\Support\Str::limit($note, 180).' Lihat detail order untuk catatan lengkap.'
                    : 'Pekerja sudah mulai mengerjakan task "'.$order->job->title.'".',
                [
                    'order_id' => $order->id,
                    'type' => $isRevision ? 'revision_requested' : 'order_started',
                    'note' => $isRevision ? $note : null,
                ],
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
