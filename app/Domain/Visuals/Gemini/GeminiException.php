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
 * answer was a 200 without an image.
 */
abstract class GeminiException extends RuntimeException
{
    private const int MAX_API_MESSAGE_LENGTH = 300;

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
     * Error body: `{"error": {"code": 400, "message": "…", "status": "INVALID_ARGUMENT", "details": [{"reason": …}]}}`.
     *
     * @param  (Closure(string): string)|null  $redact  removes secrets from texts that come from the API
     */
    public static function fromResponse(#[\SensitiveParameter] Response $response, #[\SensitiveParameter] ?Closure $redact = null): self
    {
        $status = $response->status();
        [$code, $apiMessage, $reasons] = self::parseErrorBody($response->json());

        $class = match (true) {
            $status === 429 => GeminiRateLimited::class,
            $status >= 500, $status === 408, $status === 425 => GeminiServerError::class,
            $status === 401, $status === 403, in_array('API_KEY_INVALID', $reasons, true) => GeminiAuthFailed::class,
            default => GeminiInvalidRequest::class,
        };

        $code = $code !== null ? self::safe($code, $redact) : null;
        $message = sprintf('Gemini HTTP %d%s', $status, $code !== null ? " ({$code})" : '');
        if ($apiMessage !== null) {
            $message .= ': '.self::safe($apiMessage, $redact);
        }

        $exception = new $class($message, $status, $code);

        return $exception instanceof GeminiRateLimited
            ? $exception->withRetryAfter(self::retryAfterSeconds($response))
            : $exception;
    }

    /**
     * Error without an HTTP status: refused before calling, connection failure, or a 200 without an image.
     */
    public static function withoutStatus(string $code, string $message): static
    {
        return new static("Gemini ({$code}): {$message}", null, $code);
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
    private static function retryAfterSeconds(#[\SensitiveParameter] Response $response): ?int
    {
        $value = trim($response->header('Retry-After'));

        return preg_match('/^\d{1,9}$/', $value) === 1 ? (int) $value : null;
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: list<string>} status code, message, detail reasons
     */
    private static function parseErrorBody(mixed $body): array
    {
        $error = is_array($body) ? ($body['error'] ?? null) : null;

        if (is_string($error)) {
            return [null, $error, []];
        }

        if (! is_array($error)) {
            return [null, null, []];
        }

        $reasons = [];
        foreach (is_array($error['details'] ?? null) ? $error['details'] : [] as $detail) {
            if (is_array($detail) && is_string($detail['reason'] ?? null)) {
                $reasons[] = $detail['reason'];
            }
        }

        return [
            is_string($error['status'] ?? null) && $error['status'] !== '' ? $error['status'] : null,
            is_string($error['message'] ?? null) && $error['message'] !== '' ? $error['message'] : null,
            $reasons,
        ];
    }
}
