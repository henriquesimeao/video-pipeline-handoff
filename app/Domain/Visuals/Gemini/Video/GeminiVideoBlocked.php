<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini\Video;

use App\Domain\Visuals\Gemini\GeminiException;

/**
 * A 2xx interaction without a video but with text: the model or the safety filters refused. The refusal text is in
 * `refusal` (and in the message). Not retryable: change the prompt or the reference images.
 *
 * `videoUsage` holds the tokens the answer reported, when it had a `usage` object (a refusal with output tokens
 * was billed); null otherwise.
 */
final class GeminiVideoBlocked extends GeminiException
{
    public private(set) string $refusal = '';

    public private(set) ?VideoUsage $videoUsage = null;

    public static function withRefusal(string $refusal, ?VideoUsage $usage): self
    {
        $refusal = self::safe($refusal, null);
        $exception = self::withoutStatus('blocked', $refusal);
        $exception->refusal = $refusal;
        $exception->videoUsage = $usage;

        return $exception;
    }

    public function isRetryable(): bool
    {
        return false;
    }
}
