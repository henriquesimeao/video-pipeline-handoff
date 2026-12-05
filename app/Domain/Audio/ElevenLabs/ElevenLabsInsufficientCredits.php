<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

/**
 * HTTP 402 (`insufficient_credits`), or any response whose code is `quota_exceeded` / `insufficient_credits`
 * (older API versions answered 401 with `quota_exceeded`). Not retryable: the account needs credits.
 */
final class ElevenLabsInsufficientCredits extends ElevenLabsException
{
    public function isRetryable(): bool
    {
        return false;
    }
}
