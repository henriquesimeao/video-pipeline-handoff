<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

/**
 * HTTP 5xx, a connection error (`status` null, code `connection_failed`) or a successful response that cannot be
 * read (code `invalid_response`). Retryable.
 */
final class ElevenLabsServerError extends ElevenLabsException
{
    public function isRetryable(): bool
    {
        return true;
    }
}
