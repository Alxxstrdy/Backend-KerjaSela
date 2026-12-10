<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Policies\OrderPolicy;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'job_id',
    'application_id',
    'worker_id',
    'employer_id',
    'agreed_price',
    'platform_fee',
    'status',
    'due_at',
    'paid_at',
    'started_at',
    'submitted_at',
    'completed_at',
    'cancelled_at',
    'cancel_reason',
])]
#[UsePolicy(OrderPolicy::class)]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'due_at' => 'datetime',
            'paid_at' => 'datetime',
            'started_at' => 'datetime',
            'submitted_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(JobPost::class, 'job_id');
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(JobApplication::class, 'application_id');
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'worker_id');
    }

    public function employer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employer_id');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(OrderSubmission::class)->latest('revision_number');
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->latest();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->latest('id');
    }

    /** Transaksi terakhir, dipakai API untuk membaca snapshot fee yang sah. */
    public function latestPayment(): HasOne
    {
        return $this->hasOne(Payment::class)->latest('id');
    }

    public function scopeForWorker(Builder $query, int $workerId): Builder
    {
        return $query->where('worker_id', $workerId);
    }

    public function scopeForEmployer(Builder $query, int $employerId): Builder
    {
        return $query->where('employer_id', $employerId);
    }

    public function scopeWithStatus(Builder $query, OrderStatus|array $status): Builder
    {
        return $query->whereIn('status', is_array($status) ? $status : [$status]);
    }
}
