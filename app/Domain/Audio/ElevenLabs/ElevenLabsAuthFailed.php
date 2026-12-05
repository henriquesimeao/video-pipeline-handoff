<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

/**
 * HTTP 401/403, or no API key configured (`status` null, code `missing_api_key`). Not retryable.
 */
final class ElevenLabsAuthFailed extends ElevenLabsException
{
    public function isRetryable(): bool
    {
        return false;
    }
}
