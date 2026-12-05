<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Failure talking to ElevenLabs. The message is safe to log and show: it never contains the API key nor the
 * text sent for synthesis, only the HTTP status, the API error code and the API message (truncated).
 *
 * The key is never passed to these factories: the client hands {@see fromResponse()} a redaction closure that
 * holds it. That closure and the response (whose transfer stats keep the request headers) are
 * `#[\SensitiveParameter]`, so neither shows up in a stack trace.
 *
 * `status` is null when the request never got an HTTP answer (connection error) or was refused before calling.
 */
abstract class ElevenLabsException extends RuntimeException
{
    private const int MAX_API_MESSAGE_LENGTH = 300;

    final public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $requestId = null,
    ) {
        parent::__construct($message, $status ?? 0);
    }

    /**
     * Whether the same request may succeed later (the job retries; the client never does).
     */
    abstract public function isRetryable(): bool;

    /**
     * Exception for an unsuccessful response, by status (and by code for credit errors):
     * 429 → rate limited; 5xx, 408 and 425 → server error (retryable); 402 or `quota_exceeded`/`insufficient_credits`
     * → insufficient credits; 401/403 → auth failed; anything else → invalid request.
     *
     * @param  (Closure(string): string)|null  $redact  removes secrets from texts that come from the API
     */
    public static function fromResponse(#[\SensitiveParameter] Response $response, #[\SensitiveParameter] ?Closure $redact = null): self
    {
        $status = $response->status();
        [$code, $apiMessage, $requestId] = self::parseErrorBody($response->json());
        $requestId ??= self::header($response, 'request-id');

        $class = match (true) {
            $status === 429 => ElevenLabsRateLimited::class,
            $status >= 500, $status === 408, $status === 425 => ElevenLabsServerError::class,
            $status === 402, in_array($code, ['quota_exceeded', 'insufficient_credits'], true) => ElevenLabsInsufficientCredits::class,
            $status === 401, $status === 403 => ElevenLabsAuthFailed::class,
            default => ElevenLabsInvalidRequest::class,
        };

        $code = $code !== null ? self::safe($code, $redact) : null;
        $message = sprintf('ElevenLabs HTTP %d%s', $status, $code !== null ? " ({$code})" : '');
        if ($apiMessage !== null) {
            $message .= ': '.self::safe($apiMessage, $redact);
        }

        $exception = new $class($message, $status, $code, $requestId !== null ? self::safe($requestId, $redact) : null);

        return $exception instanceof ElevenLabsRateLimited
            ? $exception->withRetryAfter(self::retryAfterSeconds($response))
            : $exception;
    }

    /**
     * `Retry-After` as seconds from now: a non-negative integer, or an HTTP date (past dates → 0). Null when absent
     * or unreadable.
     */
    private static function retryAfterSeconds(#[\SensitiveParameter] Response $response): ?int
    {
        $value = trim($response->header('Retry-After'));

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{1,9}$/', $value) === 1) {
            return (int) $value;
        }

        $date = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $value, new \DateTimeZone('UTC'));

        return $date === false ? null : max(0, $date->getTimestamp() - CarbonImmutable::now()->getTimestamp());
    }

    /**
     * Error without an HTTP status: refused before calling (text too long, missing key), connection failure,
     * or a successful response that cannot be read.
     */
    public static function withoutStatus(string $code, string $message): static
    {
        return new static("ElevenLabs ({$code}): {$message}", null, $code);
    }

    /**
     * Secrets removed, long API texts cut.
     *
     * @param  (Closure(string): string)|null  $redact
     */
    protected static function safe(string $text, #[\SensitiveParameter] ?Closure $redact): string
    {
        if ($redact !== null) {
            $text = $redact($text);
        }

        return mb_strimwidth(trim($text), 0, self::MAX_API_MESSAGE_LENGTH, '…');
    }

    /**
     * Reads `{"detail": {type, code, message, request_id}}`, the older `{"detail": {status, message}}`,
     * `{"detail": "text"}` and the validation list `{"detail": [{"msg": …, "type": …}]}`.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string} code, message, request id
     */
    private static function parseErrorBody(mixed $body): array
    {
        $detail = is_array($body) ? ($body['detail'] ?? null) : null;

        if (is_string($detail)) {
            return [null, $detail, null];
        }

        if (is_array($detail) && array_is_list($detail)) {
            $first = $detail[0] ?? null;

            return is_array($first)
                ? [self::stringOrNull($first['type'] ?? null), self::stringOrNull($first['msg'] ?? null), null]
                : [null, null, null];
        }

        if (is_array($detail)) {
            return [
                self::stringOrNull($detail['code'] ?? null)
                    ?? self::stringOrNull($detail['status'] ?? null)
                    ?? self::stringOrNull($detail['type'] ?? null),
                self::stringOrNull($detail['message'] ?? null),
                self::stringOrNull($detail['request_id'] ?? null),
            ];
        }

        return [null, null, null];
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    protected static function header(Response $response, string $name): ?string
    {
        $value = $response->header($name);

        return $value !== '' ? $value : null;
    }
}
