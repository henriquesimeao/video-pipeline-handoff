<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini;

use Closure;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Failure talking to the Gemini API. The message is safe to log and show: it never contains the API key, only the
 * HTTP status, the API status code (e.g. `RESOURCE_EXHAUSTED`) and the API message (truncated), or the model's
 * refusal text for {@see GeminiBlocked}.
 *
 * The key is never passed to these factories: the client hands {@see fromResponse()} a redaction closure that holds
 * it. That closure and the response (whose transfer stats keep the request headers) are `#[\SensitiveParameter]`,
 * so neither shows up in a stack trace.
 *
 * `status` is null when the request never got an HTTP answer (connection error), was refused before calling, or the
 * answer was a 200 without a usable image.
 *
 * `retryAfterSeconds` is the wait the API asked for: the larger of the `Retry-After` header (seconds) and the
 * `google.rpc.RetryInfo` detail's `retryDelay` (e.g. `"30s"`) of the error body; null when neither is given.
 */
abstract class GeminiException extends RuntimeException
{
    private const int MAX_API_MESSAGE_LENGTH = 300;

    private const string RETRY_INFO_TYPE = 'type.googleapis.com/google.rpc.RetryInfo';

    public private(set) ?int $retryAfterSeconds = null;

    /**
     * Tokens the response reported in its `usage`, for 200 answers that were not usable ({@see GeminiInvalidResponse})
     * or were a refusal ({@see GeminiBlocked}); null when the answer had no `usage` (decision 88).
     */
    public private(set) ?GeminiUsage $usage = null;

    final public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly ?string $errorCode = null,
    ) {
        parent::__construct($message, $status ?? 0);
    }

    /**
     * Whether the same request may succeed later (the job retries; the client never does).
     */
    abstract public function isRetryable(): bool;

    /**
     * Exception for an unsuccessful response: 429 → rate limited; 5xx, 408 and 425 → server error (retryable);
     * 401/403, or a 400 whose reason is `API_KEY_INVALID` → auth failed; anything else → invalid request.
     *
     * Error body: `{"error": {"code": 400, "message": "…", "status": "INVALID_ARGUMENT", "details": [{"reason": …},
     * {"@type": "type.googleapis.com/google.rpc.RetryInfo", "retryDelay": "30s"}]}}`.
     *
     * @param  (Closure(string): string)|null  $redact  removes secrets from texts that come from the API
     */
    public static function fromResponse(#[\SensitiveParameter] Response $response, #[\SensitiveParameter] ?Closure $redact = null): self
    {
        $status = $response->status();
        $error = self::parseErrorBody($response->json());

        $class = match (true) {
            $status === 429 => GeminiRateLimited::class,
            $status >= 500, $status === 408, $status === 425 => GeminiServerError::class,
            $status === 401, $status === 403, in_array('API_KEY_INVALID', $error['reasons'], true) => GeminiAuthFailed::class,
            default => GeminiInvalidRequest::class,
        };

        $code = $error['code'] !== null ? self::safe($error['code'], $redact) : null;
        $message = sprintf('Gemini HTTP %d%s', $status, $code !== null ? " ({$code})" : '');
        if ($error['message'] !== null) {
            $message .= ': '.self::safe($error['message'], $redact);
        }

        $header = self::retryAfterHeader($response);
        $retryAfter = $header === null && $error['retry_delay'] === null ? null : max($header ?? 0, $error['retry_delay'] ?? 0);

        return (new $class($message, $status, $code))->withRetryAfter($retryAfter);
    }

    /**
     * Error without an HTTP status: refused before calling, connection failure, or a 200 without an image.
     */
    public static function withoutStatus(string $code, string $message): static
    {
        return new static("Gemini ({$code}): {$message}", null, $code);
    }

    /**
     * @internal set by {@see fromResponse()}
     */
    public function withRetryAfter(?int $seconds): static
    {
        $this->retryAfterSeconds = $seconds !== null && $seconds >= 0 ? $seconds : null;

        return $this;
    }

    /**
     * @internal set by the client for 200 answers (see {@see $usage})
     */
    public function withUsage(?GeminiUsage $usage): static
    {
        $this->usage = $usage;

        return $this;
    }

    /**
     * Secrets removed, long API texts cut, line breaks flattened.
     *
     * @param  (Closure(string): string)|null  $redact
     */
    protected static function safe(string $text, #[\SensitiveParameter] ?Closure $redact): string
    {
        if ($redact !== null) {
            $text = $redact($text);
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strimwidth($text, 0, self::MAX_API_MESSAGE_LENGTH, '…');
    }

    /**
     * `Retry-After` in seconds (integer form only; Google sends seconds). Null when absent or unreadable.
     */
    private static function retryAfterHeader(#[\SensitiveParameter] Response $response): ?int
    {
        $value = trim($response->header('Retry-After'));

        return preg_match('/^\d{1,9}$/', $value) === 1 ? (int) $value : null;
    }

    /**
     * `retryDelay` of a RetryInfo detail, rounded up to whole seconds: the protobuf JSON form `"30s"` / `"1.5s"`,
     * or `{"seconds": 30, "nanos": 0}`. Null when unreadable.
     */
    private static function retryDelaySeconds(mixed $delay): ?int
    {
        if (is_string($delay) && preg_match('/^(\d{1,9})(?:\.(\d{1,9}))?s$/', trim($delay), $match) === 1) {
            return (int) $match[1] + (isset($match[2]) && (int) $match[2] > 0 ? 1 : 0);
        }

        if (is_array($delay) && (is_int($delay['seconds'] ?? null) || (is_string($delay['seconds'] ?? null) && ctype_digit($delay['seconds'])))) {
            $nanos = $delay['nanos'] ?? 0;

            return (int) $delay['seconds'] + (is_int($nanos) && $nanos > 0 ? 1 : 0);
        }

        return null;
    }

    /**
     * @return array{code: ?string, message: ?string, reasons: list<string>, retry_delay: ?int}
     */
    private static function parseErrorBody(mixed $body): array
    {
        $parsed = ['code' => null, 'message' => null, 'reasons' => [], 'retry_delay' => null];
        $error = is_array($body) ? ($body['error'] ?? null) : null;

        if (is_string($error)) {
            $parsed['message'] = $error;

            return $parsed;
        }

        if (! is_array($error)) {
            return $parsed;
        }

        foreach (is_array($error['details'] ?? null) ? $error['details'] : [] as $detail) {
            if (! is_array($detail)) {
                continue;
            }

            if (is_string($detail['reason'] ?? null)) {
                $parsed['reasons'][] = $detail['reason'];
            }

            if (($detail['@type'] ?? null) === self::RETRY_INFO_TYPE && array_key_exists('retryDelay', $detail)) {
                $delay = self::retryDelaySeconds($detail['retryDelay']);
                $parsed['retry_delay'] = $delay === null ? $parsed['retry_delay'] : max($parsed['retry_delay'] ?? 0, $delay);
            }
        }

        $parsed['code'] = is_string($error['status'] ?? null) && $error['status'] !== '' ? $error['status'] : null;
        $parsed['message'] = is_string($error['message'] ?? null) && $error['message'] !== '' ? $error['message'] : null;

        return $parsed;
    }
}
