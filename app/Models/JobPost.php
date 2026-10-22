<?php

namespace App\Models;

use App\Enums\BudgetType;
use App\Enums\JobStatus;
use App\Enums\WorkMode;
use App\Policies\JobPolicy;
use Database\Factories\JobPostFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'employer_id',
    'title',
    'slug',
    'description',
    'category_id',
    'work_mode',
    'city_id',
    'address',
    'budget_min',
    'budget_max',
    'budget_type',
    'deadline_at',
    'spots_total',
    'spots_filled',
    'status',
    'requirements',
    'published_at',
    'views_count',
])]
#[UsePolicy(JobPolicy::class)]
class JobPost extends Model
{
    /** @use HasFactory<JobPostFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => JobStatus::class,
            'work_mode' => WorkMode::class,
            'budget_type' => BudgetType::class,
            'requirements' => 'array',
            'deadline_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    public function employer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employer_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function applications(): HasMany
    {
        return $this->hasMany(JobApplication::class, 'job_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'job_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', JobStatus::Published);
    }

    public function scopeSearch(Builder $query, ?string $keyword): Builder
    {
        if (blank($keyword)) {
            return $query;
        }

        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $keyword).'%';

        return $query->where(function (Builder $inner) use ($like): void {
            $inner->where('title', 'like', $like)
                ->orWhere('description', 'like', $like);
        });
    }

    public function getIsSpotAvailableAttribute(): bool
    {
        return $this->spots_filled < $this->spots_total;
    }
}
