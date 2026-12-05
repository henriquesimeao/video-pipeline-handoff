<?php

declare(strict_types=1);

namespace App\Domain\Music;

use InvalidArgumentException;

/**
 * `config('pipeline.music')`: model, track length, credits per minute, output format and HTTP timeout of the compose
 * call (decisions 74 and 80).
 */
final readonly class MusicSettings
{
    /** Range of `music_length_ms` accepted by `POST /v1/music`. */
    public const int MIN_LENGTH_MS = 3_000;

    public const int MAX_LENGTH_MS = 600_000;

    /** Default HTTP timeout of the compose call, in seconds (`pipeline.music.timeout`). */
    public const int DEFAULT_TIMEOUT_SECONDS = 300;

    /**
     * @param  positive-int  $creditsPerMinute
     * @param  positive-int  $timeoutSeconds
     */
    public function __construct(
        public string $modelId,
        public int $lengthMs,
        public int $creditsPerMinute,
        public string $outputFormat,
        public int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ) {
        if ($lengthMs < self::MIN_LENGTH_MS || $lengthMs > self::MAX_LENGTH_MS) {
            throw new InvalidArgumentException(sprintf(
                'pipeline.music.length_ms must be between %d and %d, got %d.', self::MIN_LENGTH_MS, self::MAX_LENGTH_MS, $lengthMs,
            ));
        }

        if (preg_match('/^[a-z0-9]+_[0-9]+(?:_[0-9]+)?$/', $outputFormat) !== 1) {
            throw new InvalidArgumentException(sprintf('pipeline.music.output_format "%s" is not a valid format.', $outputFormat));
        }

        if ($modelId === '') {
            throw new InvalidArgumentException('pipeline.music.model_id must not be empty.');
        }
    }

    /**
     * @throws InvalidArgumentException when a value is missing or out of range
     */
    public static function fromConfig(): self
    {
        $config = config('pipeline.music');
        $config = is_array($config) ? $config : [];
        $credits = $config['credits_per_minute'] ?? null;
        $length = $config['length_ms'] ?? null;
        $timeout = $config['timeout'] ?? self::DEFAULT_TIMEOUT_SECONDS;

        if (! is_int($credits) || $credits < 1) {
            throw new InvalidArgumentException('pipeline.music.credits_per_minute must be a positive integer.');
        }

        if (! is_int($length)) {
            throw new InvalidArgumentException('pipeline.music.length_ms must be an integer.');
        }

        if (! is_int($timeout) || $timeout < 1) {
            throw new InvalidArgumentException('pipeline.music.timeout must be a positive integer (seconds).');
        }

        return new self(
            modelId: is_string($config['model_id'] ?? null) ? $config['model_id'] : '',
            lengthMs: $length,
            creditsPerMinute: $credits,
            outputFormat: is_string($config['output_format'] ?? null) ? $config['output_format'] : '',
            timeoutSeconds: $timeout,
        );
    }

    /**
     * Credits a track of `$lengthMs` consumes: length in minutes × credits per minute, rounded up.
     */
    public function credits(?int $lengthMs = null): int
    {
        $lengthMs ??= $this->lengthMs;

        return intdiv($lengthMs * $this->creditsPerMinute + 59_999, 60_000);
    }

    /**
     * File extension for the output format (`mp3_48000_192` → `mp3`).
     */
    public function extension(): string
    {
        return match ($codec = explode('_', $this->outputFormat)[0]) {
            'pcm' => 'pcm',
            'ulaw', 'alaw' => 'raw',
            default => $codec,
        };
    }

    /**
     * MIME type expected for the output format, used when the response does not say.
     */
    public function mimeType(): string
    {
        return match ($this->extension()) {
            'mp3' => 'audio/mpeg',
            'opus' => 'audio/opus',
            'wav' => 'audio/wav',
            default => 'application/octet-stream',
        };
    }
}
