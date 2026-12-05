<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini;

/**
 * HTTP 401/403, a 400 with reason `API_KEY_INVALID`, or no key configured (`status` null, code `missing_api_key`).
 * Not retryable.
 */
final class GeminiAuthFailed extends GeminiException
{
    public function isRetryable(): bool
    {
        return false;
    }
}
