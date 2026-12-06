<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini\Video;

use App\Domain\Costs\CostEstimator;
use App\Domain\Costs\CostMath;
use App\Exceptions\MissingPriceException;
use InvalidArgumentException;

/**
 * Cost of a Gemini Omni clip by tokens (decision 104), at three prices per `1M tokens` of `provider_prices`
 * (provider `google`), sku derived from the model:
 * - `<model>-output-video`: video output tokens (audio included);
 * - `<model>-output-text`: text and thinking output tokens;
 * - `<model>-input`: input tokens (prompt and reference images).
 *
 * Each part is priced and rounded on its own (half-up, 4 decimals), as `CostRecorder` would store it. Parts with 0
 * tokens are skipped. Prices are those in force at the São Paulo date ({@see CostEstimator}). Computes only: the
 * spike writes no `cost_ledger` row.
 */
final readonly class VideoCost
{
    public const string PROVIDER = 'google';

    public const string UNIT_BASE = 'tokens';

    public const string PART_VIDEO = 'output_video';

    public const string PART_TEXT = 'output_text';

    public const string PART_INPUT = 'input';

    public function __construct(private CostEstimator $estimator) {}

    /**
     * @return array{output_video: string, output_text: string, input: string}
     */
    public static function skus(string $model): array
    {
        $model = strtolower($model);

        return [
            self::PART_VIDEO => $model.'-output-video',
            self::PART_TEXT => $model.'-output-text',
            self::PART_INPUT => $model.'-input',
        ];
    }

    /**
     * Cost in USD of the usage (sum of {@see breakdown()}).
     *
     * @throws MissingPriceException
     * @throws InvalidArgumentException when a price is not per tokens
     */
    public function costOf(string $model, VideoUsage $usage): string
    {
        return CostMath::add(...array_column($this->breakdown($model, $usage), 'cost_usd'));
    }

    /**
     * The priced parts with tokens, in the order video, text (with thinking), input.
     *
     * @return list<array{part: string, sku: string, tokens: int, cost_usd: string}>
     *
     * @throws MissingPriceException
     * @throws InvalidArgumentException
     */
    public function breakdown(string $model, VideoUsage $usage): array
    {
        $skus = self::skus($model);
        $tokens = [
            self::PART_VIDEO => $usage->videoOutputTokens,
            self::PART_TEXT => $usage->textOutputTokens,
            self::PART_INPUT => $usage->inputTokens,
        ];

        $parts = [];
        foreach ($tokens as $part => $count) {
            if ($count <= 0) {
                continue;
            }

            $parts[] = [
                'part' => $part,
                'sku' => $skus[$part],
                'tokens' => $count,
                'cost_usd' => $this->estimator->estimate(self::PROVIDER, $skus[$part], $count, expectedBase: self::UNIT_BASE),
            ];
        }

        return $parts;
    }
}
