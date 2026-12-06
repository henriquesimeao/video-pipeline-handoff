<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini\Video;

use App\Domain\Visuals\Gemini\GeminiException;

/**
 * The clip did not arrive in time (`status` null):
 * - `request_timeout`: the generation call got no answer within the HTTP timeout. Google may still have generated
 *   (and billed) the clip;
 * - `file_timeout`: with `delivery: uri`, the file was not `ACTIVE` within the polling limit. The clip was
 *   generated; `fileId` names it so it can be downloaded later.
 *
 * Not retryable: a new call pays for a new clip.
 */
final class GeminiVideoTimedOut extends GeminiException
{
    public const string REQUEST_TIMEOUT = 'request_timeout';

    public const string FILE_TIMEOUT = 'file_timeout';

    public private(set) ?string $fileId = null;

    public static function request(int $seconds): self
    {
        return self::withoutStatus(self::REQUEST_TIMEOUT, sprintf('no answer within %d s; the clip may have been generated and billed.', $seconds));
    }

    public static function file(string $fileId, int $seconds, string $lastState): self
    {
        $exception = self::withoutStatus(self::FILE_TIMEOUT, sprintf(
            'the file %s was not ACTIVE after %d s (last state: %s); the clip was generated and may still become available.',
            $fileId,
            $seconds,
            $lastState,
        ));
        $exception->fileId = $fileId;

        return $exception;
    }

    public function isRetryable(): bool
    {
        return false;
    }
}
