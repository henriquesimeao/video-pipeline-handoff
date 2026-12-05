<?php

declare(strict_types=1);

namespace App\Domain\Channels;

use App\Models\Channel;

/**
 * Audio settings of a channel, read from `channels.style.audio` (decision 55). See {@see Channel} for the JSON keys.
 *
 * Captions are never burned into a video (decision 82): a `burn_captions_long` key left in an existing style is ignored.
 */
final readonly class ChannelAudioStyle
{
    public const int DEFAULT_PAUSE_BETWEEN_SCENES_MS = 300;

    public const int DEFAULT_PAUSE_SECTION_CHANGE_MS = 700;

    public const int MAX_PAUSE_MS = 5000;

    public function __construct(
        public int $pauseBetweenScenesMs = self::DEFAULT_PAUSE_BETWEEN_SCENES_MS,
        public int $pauseSectionChangeMs = self::DEFAULT_PAUSE_SECTION_CHANGE_MS,
    ) {}

    /**
     * Builds the settings from the decoded `style.audio` object. Pauses must be integers from 0 to
     * {@see self::MAX_PAUSE_MS}; a float with an integral value counts as that integer (`900.0` → 900, as in
     * decision 45). Anything else uses the default.
     *
     * @param  array<array-key, mixed>  $audio
     */
    public static function fromArray(array $audio): self
    {
        return new self(
            pauseBetweenScenesMs: self::pause($audio['pause_between_scenes_ms'] ?? null, self::DEFAULT_PAUSE_BETWEEN_SCENES_MS),
            pauseSectionChangeMs: self::pause($audio['pause_section_change_ms'] ?? null, self::DEFAULT_PAUSE_SECTION_CHANGE_MS),
        );
    }

    private static function pause(mixed $value, int $default): int
    {
        // The range check comes first so out-of-range floats (and INF/NAN) are never cast to int.
        if (is_float($value) && $value >= 0 && $value <= self::MAX_PAUSE_MS && floor($value) === $value) {
            $value = (int) $value;
        }

        return is_int($value) && $value >= 0 && $value <= self::MAX_PAUSE_MS ? $value : $default;
    }
}
