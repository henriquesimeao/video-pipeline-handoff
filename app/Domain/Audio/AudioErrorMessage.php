<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use App\Domain\Audio\ElevenLabs\ElevenLabsAuthFailed;
use App\Domain\Audio\ElevenLabs\ElevenLabsException;
use App\Domain\Audio\ElevenLabs\ElevenLabsInsufficientCredits;
use App\Domain\Audio\ElevenLabs\ElevenLabsRateLimited;
use App\Domain\Audio\ElevenLabs\ElevenLabsServerError;
use App\Jobs\Audio\GenerateSceneAudio;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Throwable;

/**
 * pt_BR messages stored in `pipeline_steps.error` for failed audio steps. ElevenLabs exception messages are safe
 * (never the API key nor the text sent), so they are appended as the technical detail.
 */
final class AudioErrorMessage
{
    private const int MAX_DETAIL_LENGTH = 300;

    public static function forElevenLabs(ElevenLabsException $exception, int $attempts): string
    {
        $message = match (true) {
            $exception->errorCode === 'text_too_long' => 'A narração desta cena passa do limite de caracteres do modelo da voz.',
            $exception->errorCode === 'voice_unavailable' => 'A voz do canal foi excluída: restaure-a em Vozes ou escolha outra voz no canal.',
            $exception->errorCode === 'missing_api_key' => 'ELEVENLABS_API_KEY não está configurada no .env.',
            $exception->errorCode === 'invalid_pronunciation_dictionary' => 'O dicionário de pronúncia da voz está em formato inválido (use «id» ou «id:versão»).',
            $exception instanceof ElevenLabsRateLimited => sprintf('A ElevenLabs recusou por limite de uso (HTTP 429) em %d tentativa(s).', $attempts),
            $exception instanceof ElevenLabsServerError => sprintf('A ElevenLabs falhou ou não respondeu em %d tentativa(s).', $attempts),
            $exception instanceof ElevenLabsInsufficientCredits => 'A conta da ElevenLabs não tem créditos suficientes.',
            $exception instanceof ElevenLabsAuthFailed => 'A ElevenLabs recusou a chave da API: confira ELEVENLABS_API_KEY no .env.',
            default => 'A ElevenLabs recusou o pedido desta cena.',
        };

        return $message.' Detalhe: '.self::detail($exception->getMessage());
    }

    public static function unexpected(Throwable $exception): string
    {
        return sprintf(
            'Erro inesperado ao gerar o áudio desta cena (%s): %s',
            class_basename($exception),
            self::detail($exception->getMessage()),
        );
    }

    /**
     * Message when the queue gives up on the job ({@see GenerateSceneAudio::failed()}): timed out,
     * too many attempts, or an unexpected failure.
     */
    public static function jobFailed(?Throwable $exception, int $timeoutSeconds): string
    {
        return match (true) {
            $exception instanceof TimeoutExceededException => sprintf(
                'A geração desta cena passou do tempo limite (%d s) em todas as tentativas. Use «Tentar de novo».',
                $timeoutSeconds,
            ),
            $exception instanceof MaxAttemptsExceededException => 'A geração desta cena esgotou as tentativas da fila. Use «Tentar de novo».',
            $exception === null => 'Erro inesperado ao gerar o áudio desta cena.',
            default => self::unexpected($exception),
        };
    }

    /**
     * Message of a retryable failure while the job waits for the next attempt.
     */
    public static function retrying(ElevenLabsException $exception, int $attempt, int $delaySeconds): string
    {
        return sprintf(
            'Tentativa %d falhou; nova tentativa em %d s. Detalhe: %s',
            $attempt,
            $delaySeconds,
            self::detail($exception->getMessage()),
        );
    }

    private static function detail(string $message): string
    {
        return mb_strimwidth(trim(str_replace(["\r", "\n"], ' ', $message)), 0, self::MAX_DETAIL_LENGTH, '…');
    }
}
