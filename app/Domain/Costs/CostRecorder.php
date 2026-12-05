<?php

declare(strict_types=1);

namespace App\Domain\Costs;

use App\Exceptions\MissingPriceException;
use App\Models\Channel;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\Video;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Records a paid provider call in `cost_ledger` with the price in force.
 */
final readonly class CostRecorder
{
    public function __construct(private CostEstimator $estimator) {}

    /**
     * Stores `$units` (in the price's base unit, e.g. chars for a `1k chars` price; rounded half-up to 4 decimals),
     * `unit_type` = that base unit and `cost_usd = units × unit_price / scale` rounded half-up to 4 decimals.
     * `$at` (default: now) picks the price in force.
     *
     * `$video` must belong to `$channel` and `$step` to `$video`; when only `$step` is given, its video is used.
     *
     * @throws MissingPriceException when no price is in force for provider + sku at `$at`
     * @throws InvalidArgumentException when the units are invalid or video/step/channel do not match
     */
    public function record(
        string $provider,
        string $sku,
        string $operation,
        string|int $units,
        Channel $channel,
        ?Video $video = null,
        ?PipelineStep $step = null,
        ?CarbonInterface $at = null,
    ): CostLedger {
        $units = CostMath::amount($units, 'units');

        if ($step !== null) {
            if ($video === null) {
                $video = Video::query()->findOrFail($step->video_id);
            } elseif ($step->video_id !== $video->getKey()) {
                throw new InvalidArgumentException('The pipeline step does not belong to the video.');
            }
        }

        if ($video !== null && $video->resolveChannel()->getKey() !== $channel->getKey()) {
            throw new InvalidArgumentException('The video does not belong to the channel.');
        }

        $price = $this->estimator->priceFor($provider, $sku, $at);

        return CostLedger::query()->create([
            'channel_id' => $channel->getKey(),
            'video_id' => $video?->getKey(),
            'pipeline_step_id' => $step?->getKey(),
            'provider_price_id' => $price->getKey(),
            'provider' => $price->provider,
            'operation' => $operation,
            'units' => $units,
            'unit_type' => UnitType::parse($price->unit_type)->base,
            'cost_usd' => $this->estimator->costFor($price, $units),
        ]);
    }
}
