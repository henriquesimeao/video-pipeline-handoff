<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Costs\CostMath;
use App\Domain\Costs\CostRecorder;
use App\Domain\Costs\UnitType;
use App\Models\Channel;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\ProviderPrice;
use App\Models\Video;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: 1 000 base units of a new price, for a new channel, with no video. `provider`, `unit_type` and
 * `cost_usd` follow the price, as {@see CostRecorder} would store them.
 *
 * @extends Factory<CostLedger>
 */
final class CostLedgerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'channel_id' => Channel::factory(),
            'video_id' => null,
            'pipeline_step_id' => null,
            'provider_price_id' => ProviderPrice::factory(),
            'provider' => fn (array $attributes): string => self::price($attributes)->provider,
            'operation' => 'tts',
            'units' => '1000.0000',
            'unit_type' => fn (array $attributes): string => UnitType::parse(self::price($attributes)->unit_type)->base,
            'cost_usd' => function (array $attributes): string {
                $price = self::price($attributes);

                return CostMath::cost(
                    CostMath::amount($attributes['units'], 'units'),
                    (string) $price->unit_price_usd,
                    UnitType::parse($price->unit_type)->scale,
                );
            },
        ];
    }

    /**
     * A cost of `$video`, on the video's channel.
     */
    public function forVideo(Video $video, ?PipelineStep $step = null): static
    {
        return $this->state([
            'channel_id' => $video->resolveChannel()->getKey(),
            'video_id' => $video->getKey(),
            'pipeline_step_id' => $step?->getKey(),
        ]);
    }

    /**
     * Uses `$price` and stores `$costUsd` as given (no recomputation).
     */
    public function cost(string $costUsd, ?ProviderPrice $price = null): static
    {
        return $this->state(array_filter([
            'provider_price_id' => $price?->getKey(),
            'cost_usd' => $costUsd,
        ], fn (mixed $value): bool => $value !== null));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function price(array $attributes): ProviderPrice
    {
        return ProviderPrice::query()->findOrFail($attributes['provider_price_id']);
    }
}
