<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

use Illuminate\Support\Facades\Log;

/**
 * What an ElevenLabs model supports, from `config('pipeline.elevenlabs.models')` (decision 61).
 *
 * The map is read with `[$modelId]`, never with dot notation, because model ids may contain dots.
 * A model missing from the config (or with a malformed entry) gets conservative defaults, logged as a warning:
 * 5000 characters, no audio tags, no request stitching, no `language_code`, 1 credit per character.
 */
final readonly class ModelCapabilities
{
    public const int DEFAULT_MAX_CHARS = 5_000;

    public const float DEFAULT_CREDITS_PER_CHAR = 1.0;

    public function __construct(
        public string $modelId,
        public int $maxChars,
        public bool $audioTags,
        public bool $stitching,
        public bool $languageCode,
        public float $creditsPerChar,
        public bool $known,
    ) {}

    public static function for(string $modelId): self
    {
        $models = config('pipeline.elevenlabs.models');
        $entry = is_array($models) ? ($models[$modelId] ?? null) : null;
        $credits = is_array($entry) ? ($entry['credits_per_char'] ?? null) : null;

        if (is_array($entry)
            && is_int($entry['max_chars'] ?? null) && $entry['max_chars'] > 0
            && is_bool($entry['audio_tags'] ?? null)
            && is_bool($entry['stitching'] ?? null)
            && is_bool($entry['language_code'] ?? null)
            && (is_int($credits) || is_float($credits)) && is_finite((float) $credits) && $credits > 0) {
            return new self(
                $modelId, $entry['max_chars'], $entry['audio_tags'], $entry['stitching'], $entry['language_code'], (float) $credits, true,
            );
        }

        Log::warning('ElevenLabs model without capabilities in config/pipeline.php; using conservative defaults.', [
            'model_id' => $modelId,
        ]);

        return new self($modelId, self::DEFAULT_MAX_CHARS, false, false, false, self::DEFAULT_CREDITS_PER_CHAR, false);
    }

    /**
     * Credits billed for `$characters` characters sent: ceil(characters × credits_per_char), in bcmath
     * (no float rounding: 3 characters at 0.5 → 2 credits; 10 at 0.3 → 3, never 4).
     */
    public function creditsFor(int $characters): int
    {
        $rate = number_format($this->creditsPerChar, 6, '.', '');

        return (int) bcceil(bcmul((string) max(0, $characters), $rate, 6));
    }
}
