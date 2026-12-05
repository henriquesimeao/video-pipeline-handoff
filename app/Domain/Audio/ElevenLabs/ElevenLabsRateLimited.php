<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

/**
 * HTTP 429 (`rate_limit_exceeded`, `concurrent_limit_exceeded`, `system_busy`). Retryable.
 */
final class ElevenLabsRateLimited extends ElevenLabsException
{
    public function isRetryable(): bool
    {
        return true;
    }
}
