<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

use Illuminate\Support\Facades\Log;

/**
 * What an ElevenLabs model supports, from `config('pipeline.elevenlabs.models')` (decision 61).
 *
 * A model missing from the config (or with a malformed entry) gets conservative defaults, logged as a warning:
 * 5000 characters, no audio tags, no request stitching, no `language_code`.
 */
final readonly class ModelCapabilities
{
    public const int DEFAULT_MAX_CHARS = 5_000;

    public function __construct(
        public string $modelId,
        public int $maxChars,
        public bool $audioTags,
        public bool $stitching,
        public bool $languageCode,
        public bool $known,
    ) {}

    public static function for(string $modelId): self
    {
        $entry = config("pipeline.elevenlabs.models.{$modelId}");

        if (is_array($entry)
            && is_int($entry['max_chars'] ?? null) && $entry['max_chars'] > 0
            && is_bool($entry['audio_tags'] ?? null)
            && is_bool($entry['stitching'] ?? null)
            && is_bool($entry['language_code'] ?? null)) {
            return new self($modelId, $entry['max_chars'], $entry['audio_tags'], $entry['stitching'], $entry['language_code'], true);
        }

        Log::warning('ElevenLabs model without capabilities in config/pipeline.php; using conservative defaults.', [
            'model_id' => $modelId,
        ]);

        return new self($modelId, self::DEFAULT_MAX_CHARS, false, false, false, false);
    }
}
