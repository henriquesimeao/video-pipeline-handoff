<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini;

/**
 * HTTP 429 (`RESOURCE_EXHAUSTED`). Retryable. `retryAfterSeconds` comes from the `Retry-After` header when present.
 */
final class GeminiRateLimited extends GeminiException
{
    public private(set) ?int $retryAfterSeconds = null;

    public function isRetryable(): bool
    {
        return true;
    }

    /**
     * @internal set by {@see GeminiException::fromResponse()}
     */
    public function withRetryAfter(?int $seconds): self
    {
        $this->retryAfterSeconds = $seconds !== null && $seconds >= 0 ? $seconds : null;

        return $this;
    }
}
