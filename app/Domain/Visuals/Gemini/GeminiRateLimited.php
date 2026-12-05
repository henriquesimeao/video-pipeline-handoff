<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini;

/**
 * HTTP 429 (`RESOURCE_EXHAUSTED`). Retryable. `retryAfterSeconds` comes from the `Retry-After` header or the
 * error's `RetryInfo.retryDelay` when present (see {@see GeminiException}).
 */
final class GeminiRateLimited extends GeminiException
{
    public function isRetryable(): bool
    {
        return true;
    }
}
