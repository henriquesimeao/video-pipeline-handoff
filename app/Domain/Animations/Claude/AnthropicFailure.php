<?php

declare(strict_types=1);

namespace App\Domain\Animations\Claude;

use RuntimeException;

/**
 * A Claude call that gave no usable answer. The message is pt_BR and safe to print and store: it never holds the API
 * key (texts that come from the API go through the client's redaction first) and never the prompt.
 *
 * `usage` is set when the API answered and billed the call (refusal, answer cut at `max_tokens` or at the context
 * window, answer without text, a stream that ended early or broke after `message_start` — then with the usage
 * received so far): the pilot records it in the ledger. {@see endsRun()} is true when another call would not help
 * (missing key, HTTP or connection error, refusal); a cut or empty answer is worth a correction call.
 */
final class AnthropicFailure extends RuntimeException
{
    public const string MISSING_KEY = 'missing_api_key';

    public const string REFUSAL = 'refusal';

    public const string MAX_TOKENS = 'max_tokens';

    public const string CONTEXT_WINDOW = 'model_context_window_exceeded';

    public const string NO_TEXT = 'no_text';

    public const string INCOMPLETE = 'incomplete_stream';

    public const string HTTP = 'http_error';

    public const string CONNECTION = 'connection_failed';

    private const int MAX_API_MESSAGE_LENGTH = 300;

    private function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly ?AnthropicUsage $usage = null,
        public readonly ?int $status = null,
    ) {
        parent::__construct($message, $status ?? 0);
    }

    public function endsRun(): bool
    {
        return in_array($this->errorCode, [self::MISSING_KEY, self::HTTP, self::CONNECTION, self::REFUSAL], true);
    }

    public static function missingKey(): self
    {
        return new self('ANTHROPIC_API_KEY não está configurada no .env; nada foi enviado ao Claude.', self::MISSING_KEY);
    }

    public static function refusal(AnthropicUsage $usage, ?string $detail = null): self
    {
        return new self(
            'O Claude recusou o pedido (stop_reason refusal)'.($detail !== null && $detail !== '' ? ': '.self::cut($detail) : '').'. Reescreva o brief.',
            self::REFUSAL,
            $usage,
        );
    }

    public static function maxTokens(AnthropicUsage $usage, int $maxTokens): self
    {
        return new self(
            sprintf('A resposta do Claude foi cortada no limite de %d tokens de saída (stop_reason max_tokens): a página não chegou inteira.', $maxTokens),
            self::MAX_TOKENS,
            $usage,
        );
    }

    /**
     * Handled like {@see maxTokens()}: the answer stopped at the model's context window, a correction call may help.
     */
    public static function contextWindow(AnthropicUsage $usage): self
    {
        return new self(
            'A resposta do Claude foi cortada no limite da janela de contexto do modelo (stop_reason model_context_window_exceeded): a página não chegou inteira.',
            self::CONTEXT_WINDOW,
            $usage,
        );
    }

    public static function noText(AnthropicUsage $usage, string $stopReason): self
    {
        return new self(sprintf('O Claude respondeu sem texto (stop_reason %s).', $stopReason), self::NO_TEXT, $usage);
    }

    public static function incomplete(?AnthropicUsage $usage): self
    {
        return new self('A resposta do Claude terminou antes do fim (stream sem stop_reason).', self::INCOMPLETE, $usage);
    }

    /**
     * @param  string|null  $type  the API error type (e.g. `overloaded_error`)
     * @param  string|null  $apiMessage  already redacted
     * @param  AnthropicUsage|null  $usage  the usage received before the error, when it came inside a stream that had
     *                                      already started (an `error` event after `message_start`)
     */
    public static function http(int $status, ?string $type, ?string $apiMessage, ?AnthropicUsage $usage = null): self
    {
        $message = sprintf('Falha na API do Claude: HTTP %d%s', $status, $type !== null && $type !== '' ? " ({$type})" : '');
        if ($apiMessage !== null && trim($apiMessage) !== '') {
            $message .= ': '.self::cut($apiMessage);
        }

        return new self($message.'.', self::HTTP, $usage, $status);
    }

    /**
     * @param  AnthropicUsage|null  $usage  the usage received before the connection broke, when the stream had started
     */
    public static function connection(bool $timedOut, ?AnthropicUsage $usage = null): self
    {
        return new self(
            $timedOut
                ? 'Falha na API do Claude: tempo esgotado esperando a resposta (pode ter sido cobrada; confira no console da Anthropic).'
                : 'Falha na API do Claude: não foi possível conectar.',
            self::CONNECTION,
            $usage,
        );
    }

    private static function cut(string $text): string
    {
        return mb_strimwidth(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, self::MAX_API_MESSAGE_LENGTH, '…');
    }
}
