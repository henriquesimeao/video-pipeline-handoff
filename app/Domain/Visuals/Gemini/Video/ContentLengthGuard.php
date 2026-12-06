<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini\Video;

use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Refuses a response by its `Content-Length` before the body is read.
 *
 * Used as the Guzzle `on_headers` option ({@see __invoke()}): when the announced length is above the cap it records
 * the length and throws, which aborts the transfer. How the HTTP client surfaces that abort varies (a connection
 * error or a response), so the caller always asks {@see tripped()} first. Without a header (chunked) nothing is
 * decided here; the caller checks the real size afterwards. {@see check()} repeats the test on a received response
 * (the HTTP fake never calls `on_headers`).
 */
final class ContentLengthGuard
{
    private ?int $tripped = null;

    public function __construct(public readonly int $maxBytes) {}

    public function __invoke(ResponseInterface $response): void
    {
        $length = self::length($response->getHeaderLine('Content-Length'));

        if ($length !== null && $length > $this->maxBytes) {
            $this->tripped = $length;

            throw new RuntimeException('Content-Length above the limit.');
        }
    }

    /**
     * The announced length that tripped the guard; null when it did not trip.
     */
    public function tripped(): ?int
    {
        return $this->tripped;
    }

    /**
     * Records and returns the announced length of a received response when above the cap; null otherwise.
     */
    public function check(Response $response): ?int
    {
        $length = self::length($response->header('Content-Length'));

        if ($length !== null && $length > $this->maxBytes) {
            $this->tripped = $length;
        }

        return $this->tripped;
    }

    private static function length(string $header): ?int
    {
        return preg_match('/^\d{1,15}$/', trim($header)) === 1 ? (int) trim($header) : null;
    }
}
