<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Costs\CostRecorder;
use App\Exceptions\ImmutableRecordException;
use Database\Factories\CostLedgerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One paid provider call: units in the price's base unit (`unit_type`, e.g. `chars`) and the cost computed with the
 * price in force (`provider_price_id`). Written by {@see CostRecorder}. Immutable (decision 41).
 */
#[Table('cost_ledger')]
#[Fillable([
    'channel_id',
    'video_id',
    'pipeline_step_id',
    'provider_price_id',
    'provider',
    'operation',
    'units',
    'unit_type',
    'cost_usd',
])]
final class CostLedger extends Model
{
    /** @use HasFactory<CostLedgerFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<Channel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Video, $this>
     */
    public function video(): BelongsTo
    {
        return $this->belongsTo(Video::class);
    }

    /**
     * @return BelongsTo<PipelineStep, $this>
     */
    public function pipelineStep(): BelongsTo
    {
        return $this->belongsTo(PipelineStep::class);
    }

    /**
     * @return BelongsTo<ProviderPrice, $this>
     */
    public function providerPrice(): BelongsTo
    {
        return $this->belongsTo(ProviderPrice::class);
    }

    protected static function booted(): void
    {
        self::updating(static function (self $entry): never {
            throw ImmutableRecordException::cannotUpdate($entry);
        });

        self::deleting(static function (self $entry): never {
            throw ImmutableRecordException::cannotDelete($entry);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'units' => 'decimal:4',
            'cost_usd' => 'decimal:4',
        ];
    }
}
