<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini;

/**
 * HTTP 5xx, 408, 425, a connection error (`status` null, code `connection_failed`) or a successful response that
 * cannot be read (code `invalid_response`: no image and no text, invalid base64, not a PNG/JPEG). Retryable.
 */
final class GeminiServerError extends GeminiException
{
    public function isRetryable(): bool
    {
        return true;
    }
}
