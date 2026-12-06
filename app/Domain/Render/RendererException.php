<?php

declare(strict_types=1);

namespace App\Domain\Render;

use Closure;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Failure talking to the internal render service. The message is safe to log and show: it carries the HTTP
 * status, the service's error code and message (truncated), never the token. `status` is null when no HTTP
 * answer came (connection error) or the call was refused before sending (missing token).
 */
abstract class RendererException extends RuntimeException
{
    private const int MAX_MESSAGE_LENGTH = 300;

    /** Longest {@see $detail} kept (the service cuts the page messages of a generated page at 2 000 too). */
    public const int MAX_DETAIL_LENGTH = 2_000;

    /**
     * @param  list<string>  $logTail  output tail of a failed HyperFrames run (snapshots), when the service sent it
     * @param  int|null  $retryAfterSeconds  the `Retry-After` header of the answer (e.g. a 503 when every snapshot slot
     *                                       is taken), in seconds
     * @param  string|null  $detail  the service's message in full (token removed, at most {@see MAX_DETAIL_LENGTH}
     *                               characters), where the exception message keeps only {@see MAX_MESSAGE_LENGTH}:
     *                               the animation pilot sends it back to Claude
     */
    final public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly ?string $errorCode = null,
        public readonly array $logTail = [],
        public readonly ?int $retryAfterSeconds = null,
        public readonly ?string $detail = null,
    ) {
        parent::__construct($message, $status ?? 0);
    }

    /**
     * Whether the same call may succeed later (callers decide; the client never retries).
     */
    abstract public function isRetryable(): bool;

    /**
     * The service refused the call because every slot of a limited pool is taken (HTTP 503, code `busy`, with
     * `Retry-After`: probes and the submit-time probe of a `character_clip` render, T18g). Nothing was queued or
     * started: the same call is made again after {@see $retryAfterSeconds}.
     */
    final public function isBusy(): bool
    {
        return $this->status === 503 && $this->errorCode === 'busy';
    }

    /**
     * Exception for an unsuccessful response: 401/403 → auth failed; 404 → not found; 5xx → server error
     * (retryable); anything else (400, 405, 413, 422) → invalid request. Reads `{"error": {code, message, log_tail?}}`.
     *
     * @param  Closure(string): string  $redact  removes the token from texts that come from the service
     */
    public static function fromResponse(#[\SensitiveParameter] Response $response, #[\SensitiveParameter] Closure $redact): self
    {
        $status = $response->status();
        $error = $response->json('error');
        $code = is_array($error) && is_string($error['code'] ?? null) ? $redact($error['code']) : null;
        $detail = is_array($error) && is_string($error['message'] ?? null) ? $redact($error['message']) : null;
        $tail = is_array($error) && is_array($error['log_tail'] ?? null)
            ? array_values(array_map(static fn (mixed $line): string => $redact(is_string($line) ? $line : ''), $error['log_tail']))
            : [];

        $class = match (true) {
            $status === 401, $status === 403 => RendererAuthFailed::class,
            $status === 404 => RenderNotFound::class,
            $status >= 500 => RendererServerError::class,
            default => RendererInvalidRequest::class,
        };

        $message = sprintf('Renderer HTTP %d%s', $status, $code !== null ? " ({$code})" : '');
        if ($detail !== null) {
            $message .= ': '.mb_strimwidth(trim($detail), 0, self::MAX_MESSAGE_LENGTH, '…');
        }

        $retryAfter = trim($response->header('Retry-After'));
        $retryAfter = preg_match('/^\d{1,6}$/', $retryAfter) === 1 ? (int) $retryAfter : null;

        return new $class($message, $status, $code, $tail, $retryAfter, $detail === null ? null : mb_substr(trim($detail), 0, self::MAX_DETAIL_LENGTH));
    }

    /**
     * Error without an HTTP status: missing token, connection failure, or a successful answer that cannot be read.
     */
    public static function withoutStatus(string $code, string $message): static
    {
        return new static("Renderer ({$code}): {$message}", null, $code);
    }
}
