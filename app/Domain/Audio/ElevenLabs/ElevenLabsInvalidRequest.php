<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

/**
 * HTTP 400/404/422 (`text_too_long`, `invalid_voice_settings`, unknown voice…) and any other 4xx, or a request
 * refused before calling (`status` null, code `text_too_long` when the text exceeds the model's `max_chars`).
 * Not retryable.
 */
final class ElevenLabsInvalidRequest extends ElevenLabsException
{
    public function isRetryable(): bool
    {
        return false;
    }
}
