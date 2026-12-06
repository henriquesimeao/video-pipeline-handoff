<?php

declare(strict_types=1);

namespace App\Domain\Animations\Claude;

use App\Domain\Costs\CostEstimator;
use App\Domain\Costs\CostMath;
use App\Domain\Costs\CostRecorder;
use App\Exceptions\MissingPriceException;
use App\Models\Channel;
use App\Models\CostLedger;
use App\Models\Video;
use InvalidArgumentException;

/**
 * Cost of a Claude call by tokens (decision 110), at two prices per `1M tokens` of `provider_prices` (provider
 * `anthropic`), sku derived from the model: `<model>-input` and `<model>-output` (thinking is billed as output).
 *
 * Each part is priced and rounded on its own (half-up, 4 decimals), as {@see CostRecorder} stores it, so the cost of
 * a usage equals the sum of the ledger rows it writes. Parts with 0 tokens are skipped (no row). Prices are those in
 * force at the São Paulo date ({@see CostEstimator}).
 *
 * Estimate before a call: input ≈ characters of system + user / `pipeline.animation.chars_per_token` (rounded up),
 * output = `pipeline.animation.estimated_output_tokens`.
 */
final readonly class AnimationCost
{
    public const string PROVIDER = 'anthropic';

    public const string UNIT_BASE = 'tokens';

    public const string OPERATION = 'animation';

    public const string PART_INPUT = 'input';

    public const string PART_OUTPUT = 'output';

    public function __construct(
        private CostEstimator $estimator,
        private CostRecorder $recorder,
    ) {}

    /**
     * @return array{input: string, output: string}
     */
    public static function skus(string $model): array
    {
        $model = strtolower($model);

        return [self::PART_INPUT => $model.'-input', self::PART_OUTPUT => $model.'-output'];
    }

    public static function estimatedInputTokens(string ...$texts): int
    {
        $ratio = config('pipeline.animation.chars_per_token');
        $ratio = (is_float($ratio) || is_int($ratio)) && $ratio > 0 ? (float) $ratio : 3.5;
        $characters = array_sum(array_map(mb_strlen(...), $texts));

        return (int) ceil($characters / $ratio);
    }

    public static function estimatedOutputTokens(): int
    {
        $tokens = config('pipeline.animation.estimated_output_tokens');

        return is_int($tokens) && $tokens > 0 ? $tokens : 24_000;
    }

    /**
     * The usage a call of these prompts is expected to have.
     */
    public static function estimatedUsage(string $system, string $user): AnthropicUsage
    {
        return new AnthropicUsage(self::estimatedInputTokens($system, $user), self::estimatedOutputTokens());
    }

    /**
     * Cost in USD of the usage.
     *
     * @throws MissingPriceException
     * @throws InvalidArgumentException when a price is not per tokens
     */
    public function costOf(string $model, AnthropicUsage $usage): string
    {
        return CostMath::add('0', ...array_column($this->breakdown($model, $usage), 'cost_usd'));
    }

    /**
     * @return list<array{part: string, sku: string, tokens: int, cost_usd: string}>
     *
     * @throws MissingPriceException
     * @throws InvalidArgumentException
     */
    public function breakdown(string $model, AnthropicUsage $usage): array
    {
        $parts = [];

        foreach (self::tokensByPart($model, $usage) as $part => [$sku, $tokens]) {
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
     * Fails before any call when a price is missing or not per tokens (both parts are checked).
     *
     * @throws MissingPriceException
     * @throws InvalidArgumentException
     */
    public function assertPriced(string $model): void
    {
        $this->breakdown($model, new AnthropicUsage(1, 1));
    }

    /**
     * Writes one `cost_ledger` row per part with tokens (operation `animation`, units = tokens, the video, no step).
     *
     * @return list<CostLedger>
     *
     * @throws MissingPriceException
     * @throws InvalidArgumentException
     */
    public function record(string $model, AnthropicUsage $usage, Channel $channel, Video $video): array
    {
        $rows = [];

        foreach (self::tokensByPart($model, $usage) as [$sku, $tokens]) {
            $rows[] = $this->recorder->record(self::PROVIDER, $sku, self::OPERATION, $tokens, $channel, $video, expectedBase: self::UNIT_BASE);
        }

        return $rows;
    }

    /**
     * @return array<string, array{string, int}> part → [sku, tokens], parts with 0 tokens left out
     */
    private static function tokensByPart(string $model, AnthropicUsage $usage): array
    {
        $skus = self::skus($model);
        $parts = [];

        foreach ([self::PART_INPUT => $usage->billedInputTokens(), self::PART_OUTPUT => $usage->outputTokens] as $part => $tokens) {
            if ($tokens > 0) {
                $parts[$part] = [$skus[$part], $tokens];
            }
        }

        return $parts;
    }
}
