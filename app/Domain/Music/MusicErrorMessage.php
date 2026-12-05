<?php

declare(strict_types=1);

namespace App\Domain\Music;

use App\Domain\Audio\ElevenLabs\ElevenLabsAuthFailed;
use App\Domain\Audio\ElevenLabs\ElevenLabsException;
use App\Domain\Audio\ElevenLabs\ElevenLabsInsufficientCredits;
use App\Domain\Audio\ElevenLabs\ElevenLabsRateLimited;
use App\Domain\Audio\ElevenLabs\ElevenLabsServerError;
use Throwable;

/**
 * pt_BR messages stored in `pipeline_steps.error` for the `music` step. ElevenLabs exception messages are safe
 * (never the API key nor the prompt), so they are appended as the technical detail.
 */
final class MusicErrorMessage
{
    private const int MAX_DETAIL_LENGTH = 300;

    public static function forElevenLabs(ElevenLabsException $exception, int $attempts): string
    {
        $message = match (true) {
            $exception->errorCode === 'missing_api_key' => 'ELEVENLABS_API_KEY não está configurada no .env.',
            $exception->errorCode === 'invalid_music_length' => 'A duração da trilha em pipeline.music.length_ms está fora do intervalo aceito (3 a 600 s).',
            $exception instanceof ElevenLabsRateLimited => sprintf('A ElevenLabs recusou por limite de uso (HTTP 429) em %d tentativa(s).', $attempts),
            $exception instanceof ElevenLabsServerError => sprintf('A ElevenLabs falhou ou não respondeu em %d tentativa(s).', $attempts),
            $exception instanceof ElevenLabsInsufficientCredits => 'A conta da ElevenLabs não tem créditos suficientes (a música pela API exige plano pago).',
            $exception instanceof ElevenLabsAuthFailed => 'A ElevenLabs recusou a chave da API: confira ELEVENLABS_API_KEY no .env.',
            default => 'A ElevenLabs recusou o pedido da trilha musical.',
        };

        return $message.' Detalhe: '.self::detail($exception->getMessage());
    }

    public static function unexpected(Throwable $exception): string
    {
        return sprintf(
            'Erro inesperado ao gerar a trilha musical (%s): %s',
            class_basename($exception),
            self::detail($exception->getMessage()),
        );
    }

    public static function retrying(ElevenLabsException $exception, int $attempt, int $delaySeconds): string
    {
        return sprintf(
            'Tentativa %d falhou; nova tentativa em %d s. Detalhe: %s',
            $attempt,
            $delaySeconds,
            self::detail($exception->getMessage()),
        );
    }

    /**
     * `Detalhe: <safe exception message>`.
     */
    public static function detailOf(ElevenLabsException $exception): string
    {
        return 'Detalhe: '.self::detail($exception->getMessage());
    }

    private static function detail(string $message): string
    {
        return mb_strimwidth(trim(str_replace(["\r", "\n"], ' ', $message)), 0, self::MAX_DETAIL_LENGTH, '…');
    }
}
