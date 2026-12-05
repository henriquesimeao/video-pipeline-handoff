<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini;

/**
 * A 200 answer without an image but with text: the model refused (safety or policy). The refusal text is in
 * `refusal` (and in the message). Not retryable: the same prompt gets the same answer; change the prompt.
 */
final class GeminiBlocked extends GeminiException
{
    public private(set) string $refusal = '';

    public static function withRefusal(string $refusal): self
    {
        $refusal = self::safe($refusal, null);
        $exception = self::withoutStatus('blocked', $refusal);
        $exception->refusal = $refusal;

        return $exception;
    }

    public function isRetryable(): bool
    {
        return false;
    }
}
