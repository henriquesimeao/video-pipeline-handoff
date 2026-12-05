<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

/**
 * HTTP 5xx, 408 (request timeout), 425 (too early), a connection error (`status` null, code `connection_failed`)
 * or a successful response that cannot be read (code `invalid_response`: no/empty/invalid `audio_base64`, odd PCM
 * byte count). Retryable.
 */
final class ElevenLabsServerError extends ElevenLabsException
{
    public function isRetryable(): bool
    {
        return true;
    }
}
