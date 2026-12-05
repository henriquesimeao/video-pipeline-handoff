<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini;

/**
 * HTTP 5xx, 408, 425 or a connection error (`status` null, code `connection_failed`). Retryable.
 *
 * A successful answer that cannot be used is a {@see GeminiInvalidResponse}, not this.
 */
final class GeminiServerError extends GeminiException
{
    public function isRetryable(): bool
    {
        return true;
    }
}
