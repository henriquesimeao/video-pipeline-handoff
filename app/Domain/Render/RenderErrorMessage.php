<?php

declare(strict_types=1);

namespace App\Domain\Render;

use Throwable;

/**
 * pt_BR messages of the render steps (stored in `pipeline_steps.error`): the service's error with the end of its log,
 * never the token (the client already removes it), at most {@see MAX_LENGTH} characters.
 */
final class RenderErrorMessage
{
    public const int MAX_LENGTH = 3_000;

    /** Log lines kept in a message. */
    public const int TAIL_LINES = 12;

    /**
     * @param  list<string>  $logTail
     */
    public static function failed(string $what, ?string $error, array $logTail): string
    {
        $message = sprintf('%s falhou no renderer: %s', $what, self::clean($error ?? 'sem mensagem de erro'));
        $tail = array_slice(array_values(array_filter(array_map(self::line(...), $logTail), static fn (string $line): bool => $line !== '')), -self::TAIL_LINES);

        if ($tail !== []) {
            $message .= "\nÚltimas linhas do log:\n".implode("\n", $tail);
        }

        return mb_strimwidth($message, 0, self::MAX_LENGTH, '…');
    }

    public static function refused(string $what, RendererException $exception): string
    {
        $message = sprintf('%s: o renderer recusou o pedido (%s).', $what, self::clean($exception->getMessage()));
        $tail = array_slice(array_map(self::line(...), $exception->logTail), -self::TAIL_LINES);

        if ($tail !== []) {
            $message .= "\nÚltimas linhas do log:\n".implode("\n", $tail);
        }

        return mb_strimwidth($message, 0, self::MAX_LENGTH, '…');
    }

    public static function timedOut(string $what, int $seconds): string
    {
        return sprintf(
            '%s: o renderer não terminou em %d min (limite pipeline.render.max_wait_seconds). Use «Renderizar de novo».',
            $what,
            intdiv($seconds, 60),
        );
    }

    public static function unexpected(string $what, Throwable $exception): string
    {
        return mb_strimwidth(sprintf('%s: erro inesperado (%s): %s', $what, class_basename($exception), self::clean($exception->getMessage())), 0, self::MAX_LENGTH, '…');
    }

    private static function clean(string $text): string
    {
        return mb_strimwidth(trim((string) preg_replace('/[\p{Cc}]+/u', ' ', $text)), 0, 600, '…');
    }

    private static function line(string $line): string
    {
        return mb_strimwidth(trim((string) preg_replace('/[\p{Cc}]+/u', ' ', $line)), 0, 240, '…');
    }
}
