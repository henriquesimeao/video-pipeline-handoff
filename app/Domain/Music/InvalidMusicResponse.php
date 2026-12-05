<?php

declare(strict_types=1);

namespace App\Domain\Music;

use App\Domain\Audio\ElevenLabs\ElevenLabsException;

/**
 * A successful (HTTP 200) answer of `POST /v1/music` whose body is not a usable track: not an MP3 (no `ID3` tag nor
 * MPEG frame sync at the start), shorter than {@see ElevenLabsMusicClient::MIN_AUDIO_BYTES}, or JSON/text.
 *
 * Not retryable: the same request would most likely get the same answer, and the call may have been billed, so
 * {@see MusicGenerator} records its cost (conservatively) and fails the step. Code `invalid_response`, status 200.
 */
final class InvalidMusicResponse extends ElevenLabsException
{
    public const string CODE = 'invalid_response';

    public static function because(string $reason, ?string $requestId): self
    {
        return new self('ElevenLabs HTTP 200 ('.self::CODE."): {$reason}", 200, self::CODE, $requestId);
    }

    public function isRetryable(): bool
    {
        return false;
    }
}
