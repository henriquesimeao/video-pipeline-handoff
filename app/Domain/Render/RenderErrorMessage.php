<?php

declare(strict_types=1);

namespace App\Domain\Render;

use Throwable;

/**
 * pt_BR messages of the render steps (stored in `pipeline_steps.error`): the service's error with the end of its log,
 * never the token (the client already removes it), at most {@see MAX_LENGTH} characters.
 *
 * Failures with a known `error_code` of the service ({@see forCode()}) get a pt_BR explanation that says what to do;
 * the service's own text follows as the detail. Codes without a pt_BR text (`music_too_short`, `invalid_media`,
 * unknown ones) show the service's text. Assembly warnings are shown by code too ({@see warning()}).
 */
final class RenderErrorMessage
{
    public const int MAX_LENGTH = 3_000;

    /** Log lines kept in a message. */
    public const int TAIL_LINES = 12;

    /** pt_BR text of the service's failure codes that «Renderizar de novo» fixes. */
    private const array CODES = [
        'frame_mismatch' => 'o número de quadros de uma cena (ou do vídeo montado) não bate com o planejado: use «Renderizar de novo».',
        'fps_mismatch' => 'uma cena não está na taxa de quadros do vídeo: use «Renderizar de novo».',
        'narration_longer_than_video' => 'a narração ficou mais longa que as cenas renderizadas: use «Renderizar de novo».',
        'scene_mismatch' => 'as cenas não têm o mesmo tamanho, taxa de quadros ou codec: use «Renderizar de novo».',
        'interrupted' => 'o renderizador reiniciou: use «Renderizar de novo».',
    ];

    /** pt_BR text of the assembly warnings (the job is done). */
    private const array WARNINGS = [
        'loudness_off_target' => 'Loudness do vídeo final fora do alvo (mais de 1 LU longe de −14 LUFS).',
        'true_peak_over' => 'Pico verdadeiro do vídeo final acima do limite (−1 dBTP).',
        'loudness_unmeasured' => 'Não foi possível medir o loudness do vídeo final.',
    ];

    /**
     * @param  list<string>  $logTail
     */
    public static function failed(string $what, ?string $error, array $logTail, ?string $code = null): string
    {
        $explained = self::forCode($code);
        $message = sprintf('%s falhou no renderer: %s', $what, $explained ?? self::clean($error ?? 'sem mensagem de erro'));

        if ($explained !== null && $error !== null && trim($error) !== '') {
            $message .= "\nDetalhe do renderer: ".self::clean($error);
        }

        return mb_strimwidth($message.self::tail($logTail), 0, self::MAX_LENGTH, '…');
    }

    /**
     * pt_BR explanation of a failure code of the service; null when the service's own text is shown instead.
     */
    public static function forCode(?string $code): ?string
    {
        return $code === null ? null : (self::CODES[$code] ?? null);
    }

    /**
     * pt_BR text of an assembly warning, by code; the service's message for unknown codes.
     */
    public static function warning(?string $code, string $message): string
    {
        return $code !== null && isset(self::WARNINGS[$code]) ? self::WARNINGS[$code] : $message;
    }

    public static function refused(string $what, RendererException $exception): string
    {
        $message = sprintf('%s: o renderer recusou o pedido (%s).', $what, self::clean($exception->getMessage()));

        return mb_strimwidth($message.self::tail($exception->logTail), 0, self::MAX_LENGTH, '…');
    }

    public static function timedOut(string $what, int $seconds): string
    {
        return sprintf(
            '%s: o renderer não terminou em %d min (limite pipeline.render.max_wait_seconds). Use «Renderizar de novo».',
            $what,
            intdiv($seconds, 60),
        );
    }

    public static function queueTimedOut(string $what, int $seconds): string
    {
        return sprintf(
            '%s: o renderer não começou em %d min (fila do renderer cheia ou parada; limite pipeline.render.max_queue_wait_seconds). Use «Renderizar de novo».',
            $what,
            intdiv($seconds, 60),
        );
    }

    public static function unexpected(string $what, Throwable $exception): string
    {
        return mb_strimwidth(sprintf('%s: erro inesperado (%s): %s', $what, class_basename($exception), self::clean($exception->getMessage())), 0, self::MAX_LENGTH, '…');
    }

    /**
     * @param  list<string>  $logTail
     */
    private static function tail(array $logTail): string
    {
        $tail = array_slice(array_values(array_filter(array_map(self::line(...), $logTail), static fn (string $line): bool => $line !== '')), -self::TAIL_LINES);

        return $tail === [] ? '' : "\nÚltimas linhas do log:\n".implode("\n", $tail);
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
