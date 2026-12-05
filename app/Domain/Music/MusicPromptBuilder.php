<?php

declare(strict_types=1);

namespace App\Domain\Music;

use App\Models\Channel;

/**
 * Prompt of a video's background track (decision 74), from the script's `music` and the channel style:
 * `"<mood> mood, <tempo words>, <suffix>"`, each part present only when given.
 *
 * - `music.mood`: free text from the script (control characters removed, spaces collapsed, at most 200 characters);
 * - `music.energy`: `low` / `medium` / `high` → tempo words; anything else is left out;
 * - suffix: the channel's `style.music.prompt_suffix` (same cleaning, at most 1 000 characters), else
 *   {@see self::DEFAULT_SUFFIX}.
 */
final class MusicPromptBuilder
{
    public const string DEFAULT_SUFFIX = 'instrumental background music for a narrated YouTube explainer, unobtrusive, no vocals, seamless loopable ending';

    /** @var array<string, string> */
    public const array ENERGY_WORDS = [
        'low' => 'slow tempo, calm and gentle',
        'medium' => 'moderate tempo, steady pulse',
        'high' => 'upbeat tempo, energetic drive',
    ];

    private const int MAX_MOOD_LENGTH = 200;

    private const int MAX_SUFFIX_LENGTH = 1_000;

    /**
     * @param  array<array-key, mixed>  $payloadMusic  the script's `music` object (may be empty)
     */
    public static function for(array $payloadMusic, Channel $channel): string
    {
        $mood = self::clean($payloadMusic['mood'] ?? null, self::MAX_MOOD_LENGTH);
        $energy = $payloadMusic['energy'] ?? null;

        $parts = [];
        if ($mood !== '') {
            $parts[] = "{$mood} mood";
        }

        if (is_string($energy) && isset(self::ENERGY_WORDS[$energy])) {
            $parts[] = self::ENERGY_WORDS[$energy];
        }

        $parts[] = self::suffix($channel);

        return implode(', ', $parts);
    }

    private static function suffix(Channel $channel): string
    {
        /** @var mixed $style */
        $style = $channel->getAttribute('style');
        $music = is_array($style) ? ($style['music'] ?? null) : null;
        $suffix = self::clean(is_array($music) ? ($music['prompt_suffix'] ?? null) : null, self::MAX_SUFFIX_LENGTH);

        return $suffix !== '' ? $suffix : self::DEFAULT_SUFFIX;
    }

    private static function clean(mixed $text, int $maxLength): string
    {
        if (! is_string($text)) {
            return '';
        }

        $text = (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text), " ,.;\t");

        return mb_substr($text, 0, $maxLength);
    }
}
