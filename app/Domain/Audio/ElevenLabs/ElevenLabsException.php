<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Failure talking to ElevenLabs. The message is safe to log and show: it never contains the API key nor the
 * text sent for synthesis, only the HTTP status, the API error code and the API message (truncated).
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
     * 429 → rate limited, 5xx → server error, 402 or `quota_exceeded`/`insufficient_credits` → insufficient credits,
     * 401/403 → auth failed, anything else → invalid request.
     */
    public static function fromResponse(Response $response, ?string $apiKey = null): self
    {
        $status = $response->status();
        [$code, $apiMessage, $requestId] = self::parseErrorBody($response->json());
        $requestId ??= self::header($response, 'request-id');

        $class = match (true) {
            $status === 429 => ElevenLabsRateLimited::class,
            $status >= 500 => ElevenLabsServerError::class,
            $status === 402, in_array($code, ['quota_exceeded', 'insufficient_credits'], true) => ElevenLabsInsufficientCredits::class,
            $status === 401, $status === 403 => ElevenLabsAuthFailed::class,
            default => ElevenLabsInvalidRequest::class,
        };

        $message = sprintf('ElevenLabs HTTP %d%s', $status, $code !== null ? " ({$code})" : '');
        if ($apiMessage !== null) {
            $message .= ': '.self::safe($apiMessage, $apiKey);
        }

        return new $class($message, $status, $code, $requestId);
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
     * The API key never appears in a message; long API messages are cut.
     */
    protected static function safe(string $text, ?string $apiKey): string
    {
        if ($apiKey !== null && $apiKey !== '') {
            $text = str_replace($apiKey, '[redacted]', $text);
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
