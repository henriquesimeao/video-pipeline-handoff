<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Costs\CostEstimator;
use App\Domain\Costs\CostMath;
use App\Domain\Costs\CostRecorder;
use App\Domain\Visuals\Gemini\GeminiUsage;
use App\Exceptions\MissingPriceException;
use App\Models\Channel;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\Video;
use InvalidArgumentException;

/**
 * Cost of a Gemini image by tokens (decision 88), at three prices per `1M tokens` of `provider_prices` (provider
 * `google`), sku derived from the model:
 * - `<model>-output-image`: image output tokens;
 * - `<model>-output-text`: text and thinking output tokens;
 * - `<model>-input`: input tokens.
 *
 * Each part is priced and rounded on its own (half-up, 4 decimals), exactly as {@see CostRecorder} stores it, so
 * the estimate of a usage equals the sum of the ledger rows it would write. Parts with 0 tokens are skipped (no
 * price needed, no row). Prices are those in force at the São Paulo date ({@see CostEstimator}).
 */
final readonly class ImageCost
{
    public const string PROVIDER = 'google';

    /** Base unit of the token prices (`1M tokens`). */
    public const string UNIT_BASE = 'tokens';

    public const string OPERATION = 'image';

    public const string PART_IMAGE = 'output_image';

    public const string PART_TEXT = 'output_text';

    public const string PART_INPUT = 'input';

    public function __construct(
        private CostEstimator $estimator,
        private CostRecorder $recorder,
    ) {}

    /**
     * Sku of each part for the model, e.g. `gemini-nano-banana-2.1-output-image`.
     *
     * @return array{output_image: string, output_text: string, input: string}
     */
    public static function skus(string $model): array
    {
        $model = strtolower($model);

        return [
            self::PART_IMAGE => $model.'-output-image',
            self::PART_TEXT => $model.'-output-text',
            self::PART_INPUT => $model.'-input',
        ];
    }

    /**
     * Estimate in USD of one image of the prompt before calling: {@see GeminiUsage::estimate()} of its size.
     *
     * @throws MissingPriceException
     * @throws InvalidArgumentException when a price is not per tokens
     */
    public function estimate(ImagePrompt $prompt): string
    {
        return $this->costOf($prompt->model, GeminiUsage::estimate($prompt->size, count($prompt->references)));
    }

    /**
     * Cost in USD of the usage (sum of the parts of {@see breakdown()}).
     *
     * @throws MissingPriceException
     * @throws InvalidArgumentException
     */
    public function costOf(string $model, GeminiUsage $usage): string
    {
        return CostMath::add(...array_column($this->breakdown($model, $usage), 'cost_usd'));
    }

    /**
     * The priced parts with tokens, in the order image, text (with thinking), input.
     *
     * @return list<array{part: string, sku: string, tokens: int, cost_usd: string}>
     *
     * @throws MissingPriceException
     * @throws InvalidArgumentException
     */
    public function breakdown(string $model, GeminiUsage $usage): array
    {
        $parts = [];

        foreach ($this->tokensByPart($model, $usage) as $part => [$sku, $tokens]) {
            $parts[] = [
                'part' => $part,
                'sku' => $sku,
                'tokens' => $tokens,
                'cost_usd' => $this->estimator->estimate(self::PROVIDER, $sku, $tokens, expectedBase: self::UNIT_BASE),
            ];
        }

        return $parts;
    }

    /**
     * Writes one `cost_ledger` row per part with tokens (up to three; operation `image`, units = tokens). Call
     * inside a transaction: a failure on any part must roll back the others.
     *
     * @return list<CostLedger>
     *
     * @throws MissingPriceException
     * @throws InvalidArgumentException
     */
    public function record(string $model, GeminiUsage $usage, Channel $channel, Video $video, PipelineStep $step): array
    {
        $rows = [];

        foreach ($this->tokensByPart($model, $usage) as [$sku, $tokens]) {
            $rows[] = $this->recorder->record(
                self::PROVIDER, $sku, self::OPERATION, $tokens, $channel, $video, $step,
                expectedBase: self::UNIT_BASE,
            );
        }

        return $rows;
    }

    /**
     * @return array<string, array{string, int}> part → [sku, tokens], parts with 0 tokens left out
     */
    private function tokensByPart(string $model, GeminiUsage $usage): array
    {
        $skus = self::skus($model);
        $tokens = [
            self::PART_IMAGE => $usage->imageOutputTokens,
            self::PART_TEXT => $usage->textOutputTokens,
            self::PART_INPUT => $usage->inputTokens,
        ];

        $parts = [];
        foreach ($tokens as $part => $count) {
            if ($count > 0) {
                $parts[$part] = [$skus[$part], $count];
            }
        }

        return $parts;
    }
}
