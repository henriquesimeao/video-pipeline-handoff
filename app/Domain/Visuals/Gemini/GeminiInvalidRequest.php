<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini;

/**
 * HTTP 400/404/422 and any other 4xx not covered elsewhere, or a request refused before calling (`status` null:
 * `invalid_size`, `invalid_aspect_ratio`, `empty_prompt`). Not retryable.
 */
final class GeminiInvalidRequest extends GeminiException
{
    public function isRetryable(): bool
    {
        return false;
    }
}
