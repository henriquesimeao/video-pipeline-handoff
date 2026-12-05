<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

/**
 * HTTP 429 (`rate_limit_exceeded`, `concurrent_limit_exceeded`, `system_busy`). Retryable.
 *
 * `retryAfterSeconds` comes from the `Retry-After` response header (delay in seconds or an HTTP date), null when
 * the header is absent or unreadable; the job waits that long before the next attempt.
 */
final class ElevenLabsRateLimited extends ElevenLabsException
{
    public private(set) ?int $retryAfterSeconds = null;

    public function isRetryable(): bool
    {
        return true;
    }

    /**
     * @internal set by {@see ElevenLabsException::fromResponse()}
     */
    public function withRetryAfter(?int $seconds): self
    {
        $this->retryAfterSeconds = $seconds !== null && $seconds >= 0 ? $seconds : null;

        return $this;
    }
}
