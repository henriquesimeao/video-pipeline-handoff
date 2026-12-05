<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini;

/**
 * A successful (2xx) answer whose image cannot be used (code `invalid_response`): not a JSON object, a body above
 * {@see GeminiImageClient::MAX_RESPONSE_BYTES}, neither image nor text, invalid base64, not a PNG/JPEG that GD can
 * decode, larger than {@see GeneratedImage::MAX_DIMENSION} px, or an aspect ratio more than 2 % away from the
 * requested one.
 *
 * Google answered, so the call is treated as paid: the scene step records its tokens before retrying or failing —
 * those of `usage` when the answer had one, else the estimate of one image (decision 88).
 * Retryable once; {@see withoutRetry()} marks the second one final (the step then fails).
 */
final class GeminiInvalidResponse extends GeminiException
{
    public const string CODE = 'invalid_response';

    private bool $retryable = true;

    public static function because(string $reason): self
    {
        return self::withoutStatus(self::CODE, $reason);
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }

    public function withoutRetry(): self
    {
        $this->retryable = false;

        return $this;
    }
}
