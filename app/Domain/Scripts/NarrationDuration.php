<?php

declare(strict_types=1);

namespace App\Domain\Scripts;

/**
 * Narration length estimates used before the real audio exists (150 words per minute).
 */
final class NarrationDuration
{
    public const int WORDS_PER_MINUTE = 150;

    /**
     * Words in a narration text (runs of non-whitespace characters, Unicode aware).
     */
    public static function words(string $narration): int
    {
        return count(preg_split('/\s+/u', trim($narration), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /**
     * Estimated duration in seconds for a number of words, rounded to the nearest second.
     */
    public static function estimatedSeconds(int $words): int
    {
        return (int) round($words * 60 / self::WORDS_PER_MINUTE);
    }

    /**
     * Seconds as `m:ss` (e.g. 1500 → `25:00`, 58 → `0:58`).
     */
    public static function format(int $seconds): string
    {
        return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }
}
