<?php

declare(strict_types=1);

namespace App\Domain\Animations\Claude;

/**
 * The output budget of the animation pilot (decision 110, T24h), read from `pipeline.animation` (env
 * `ANIMATION_EFFORT`, `ANIMATION_MAX_TOKENS`, `ANIMATION_ESTIMATED_OUTPUT_TOKENS`).
 *
 * Env values arrive as strings, so integers are accepted as an int or as a string of digits. The getters never
 * throw: an invalid value gives the default. {@see problems()} lists what is invalid (pt_BR, with the variable name),
 * and the pilot checks it before any paid call.
 *
 * - effort: `low`, `medium`, `high` or `xhigh` (default `medium`: at `high` Opus 5.5 spent the whole 32 000 tokens
 *   thinking in the first real run and wrote no page).
 * - max_tokens: output cap of one call, 1 000–128 000 (default 64 000; the thinking counts as output).
 * - estimated_output_tokens: output used in the estimate before a call, 1–128 000 (default 24 000).
 */
final class AnimationSettings
{
    /** @var list<string> */
    public const array EFFORTS = ['low', 'medium', 'high', 'xhigh'];

    public const string DEFAULT_EFFORT = 'medium';

    public const int DEFAULT_MAX_TOKENS = 64_000;

    public const int MIN_MAX_TOKENS = 1_000;

    public const int MAX_MAX_TOKENS = 128_000;

    public const int DEFAULT_ESTIMATED_OUTPUT_TOKENS = 24_000;

    public static function effort(): string
    {
        return self::parseEffort(config('pipeline.animation.effort')) ?? self::DEFAULT_EFFORT;
    }

    public static function maxTokens(): int
    {
        return self::maxTokensOrNull(config('pipeline.animation.max_tokens')) ?? self::DEFAULT_MAX_TOKENS;
    }

    public static function estimatedOutputTokens(): int
    {
        return self::estimatedOrNull(config('pipeline.animation.estimated_output_tokens')) ?? self::DEFAULT_ESTIMATED_OUTPUT_TOKENS;
    }

    /**
     * What is wrong with the settings, in pt_BR (empty when all is valid).
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        $problems = [];
        $effort = config('pipeline.animation.effort');
        $maxTokens = config('pipeline.animation.max_tokens');
        $estimated = config('pipeline.animation.estimated_output_tokens');

        if (self::parseEffort($effort) === null) {
            $problems[] = sprintf('ANIMATION_EFFORT inválido («%s»): use %s.', self::show($effort), implode(', ', self::EFFORTS));
        }

        if (self::maxTokensOrNull($maxTokens) === null) {
            $problems[] = sprintf('ANIMATION_MAX_TOKENS inválido («%s»): use um número inteiro de %d a %d.', self::show($maxTokens), self::MIN_MAX_TOKENS, self::MAX_MAX_TOKENS);
        }

        if (self::estimatedOrNull($estimated) === null) {
            $problems[] = sprintf('ANIMATION_ESTIMATED_OUTPUT_TOKENS inválido («%s»): use um número inteiro de 1 a %d.', self::show($estimated), self::MAX_MAX_TOKENS);
        }

        return $problems;
    }

    private static function parseEffort(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $effort = strtolower(trim($value));

        return in_array($effort, self::EFFORTS, true) ? $effort : null;
    }

    private static function maxTokensOrNull(mixed $value): ?int
    {
        return self::intInRange($value, self::MIN_MAX_TOKENS, self::MAX_MAX_TOKENS);
    }

    private static function estimatedOrNull(mixed $value): ?int
    {
        return self::intInRange($value, 1, self::MAX_MAX_TOKENS);
    }

    private static function intInRange(mixed $value, int $min, int $max): ?int
    {
        if (is_string($value) && preg_match('/^\s*\d{1,9}\s*$/', $value) === 1) {
            $value = (int) trim($value);
        }

        return is_int($value) && $value >= $min && $value <= $max ? $value : null;
    }

    private static function show(mixed $value): string
    {
        return is_scalar($value) ? mb_strimwidth((string) $value, 0, 40, '…') : get_debug_type($value);
    }
}
