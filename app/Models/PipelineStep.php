<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use Database\Factories\PipelineStepFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One step of a video's pipeline, optionally for a single scene (`scene_key`, e.g. `s007`).
 * `estimated_cost_usd` is the estimate made before the step runs; pending, paused and running steps count in the
 * video's projected total (decisions 59 and 64).
 *
 * @property PipelineStepName $step
 * @property PipelineStepStatus $status
 */
#[Fillable([
    'video_id',
    'step',
    'scene_key',
    'status',
    'attempts',
    'estimated_cost_usd',
    'error',
    'started_at',
    'finished_at',
])]
final class PipelineStep extends Model
{
    /** @use HasFactory<PipelineStepFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<Video, $this>
     */
    public function video(): BelongsTo
    {
        return $this->belongsTo(Video::class);
    }

    /**
     * @return HasMany<Asset, $this>
     */
    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }

    /**
     * @return HasMany<CostLedger, $this>
     */
    public function costLedger(): HasMany
    {
        return $this->hasMany(CostLedger::class);
    }

    /**
     * @return HasMany<BudgetApproval, $this>
     */
    public function budgetApprovals(): HasMany
    {
        return $this->hasMany(BudgetApproval::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'step' => PipelineStepName::class,
            'status' => PipelineStepStatus::class,
            'attempts' => 'integer',
            'estimated_cost_usd' => 'decimal:4',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
