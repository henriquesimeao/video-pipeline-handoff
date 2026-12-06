<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini\Video;

use App\Domain\Visuals\Gemini\GeminiException;
use WeakMap;

/**
 * What the client knew when a clip failed AFTER Google answered with a 2xx: the generation was done (and billed),
 * but there is no usable clip. The spike command reads it to show the probable cost, to write `response.json` and
 * to point at the file that can still be downloaded.
 *
 * It is attached to the exception object (a {@see WeakMap}, gone with the exception), so the existing exception
 * classes (auth, server error, invalid response, refusal, file timeout…) keep their types and a caller that only
 * catches {@see GeminiException} sees no difference. An exception without a context failed before any 2xx answer
 * (HTTP error, connection error, request timeout): nothing was generated, as far as is known.
 *
 * - `usage`: the tokens the answer reported; null when the answer had no `usage` (the caller estimates);
 * - `fileId`: the Gemini file of a `delivery: uri` answer, once known (`files/<id>`);
 * - `response`: the interaction answer without the media bytes and without the key (for `response.json`); empty when
 *   the answer was never read (e.g. refused by its `Content-Length`).
 */
final class VideoFailureContext
{
    /** @var WeakMap<GeminiException, self>|null */
    private static ?WeakMap $registry = null;

    /**
     * @param  array<array-key, mixed>  $response
     */
    private function __construct(
        public readonly ?VideoUsage $usage,
        public readonly ?string $fileId,
        public readonly array $response,
    ) {}

    /**
     * Attaches the context (the first one wins: the innermost place that knew most).
     *
     * @param  array<array-key, mixed>  $response
     */
    public static function attach(GeminiException $exception, ?VideoUsage $usage, ?string $fileId, array $response): void
    {
        self::$registry ??= new WeakMap;

        if (! isset(self::$registry[$exception])) {
            self::$registry[$exception] = new self($usage, $fileId, $response);
        }
    }

    public static function of(GeminiException $exception): ?self
    {
        return self::$registry[$exception] ?? null;
    }
}
