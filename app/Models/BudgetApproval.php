<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Costs\VideoBudget;
use App\Exceptions\ImmutableRecordException;
use Database\Factories\BudgetApprovalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Approval of a video's projected total above its budget (decision 59). `approved_limit_usd` becomes the video's
 * new limit; `budget_usd` and `estimated_total_usd` record the channel budget and the projected total at that
 * moment. Written by {@see VideoBudget::approve()}. Immutable (decision 41).
 */
#[Fillable([
    'video_id',
    'pipeline_step_id',
    'budget_usd',
    'estimated_total_usd',
    'approved_limit_usd',
    'approved_by',
    'approved_at',
    'note',
])]
final class BudgetApproval extends Model
{
    /** @use HasFactory<BudgetApprovalFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<Video, $this>
     */
    public function video(): BelongsTo
    {
        return $this->belongsTo(Video::class);
    }

    /**
     * Step that paused for this approval, if any.
     *
     * @return BelongsTo<PipelineStep, $this>
     */
    public function pipelineStep(): BelongsTo
    {
        return $this->belongsTo(PipelineStep::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    protected static function booted(): void
    {
        self::updating(static function (self $approval): never {
            throw ImmutableRecordException::cannotUpdate($approval);
        });

        self::deleting(static function (self $approval): never {
            throw ImmutableRecordException::cannotDelete($approval);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'budget_usd' => 'decimal:2',
            'estimated_total_usd' => 'decimal:4',
            'approved_limit_usd' => 'decimal:4',
            'approved_at' => 'datetime',
        ];
    }
}
