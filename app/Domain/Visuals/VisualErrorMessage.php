<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Visuals\Gemini\GeminiAuthFailed;
use App\Domain\Visuals\Gemini\GeminiBlocked;
use App\Domain\Visuals\Gemini\GeminiException;
use App\Domain\Visuals\Gemini\GeminiInvalidResponse;
use App\Domain\Visuals\Gemini\GeminiRateLimited;
use App\Domain\Visuals\Gemini\GeminiServerError;
use Throwable;

/**
 * pt_BR messages stored in `pipeline_steps.error` for failed `visual` steps (and, with `$thumbnail`, for the art of
 * the `thumbnail` step, T15). Gemini exception messages are safe (never the API key), so they are appended as the
 * technical detail.
 */
final class VisualErrorMessage
{
    public const string BLOCKED_PREFIX = 'A Gemini recusou gerar a imagem desta cena:';

    public const string THUMBNAIL_BLOCKED_PREFIX = 'A Gemini recusou gerar a arte da thumbnail:';

    private const int MAX_DETAIL_LENGTH = 300;

    public static function forGemini(GeminiException $exception, int $attempts, bool $thumbnail = false): string
    {
        if ($exception instanceof GeminiBlocked) {
            return $thumbnail
                ? self::THUMBNAIL_BLOCKED_PREFIX.' «'.self::detail($exception->refusal).'». Ajuste «seo.thumbnail.concept» (ou o título) no roteiro.'
                : self::BLOCKED_PREFIX.' «'.self::detail($exception->refusal).'». Ajuste o prompt da cena no roteiro.';
        }

        $message = match (true) {
            $exception->errorCode === 'missing_api_key' => 'GEMINI_API_KEY não está configurada no .env.',
            $exception instanceof GeminiInvalidResponse => sprintf(
                'A Gemini respondeu, mas a imagem não pôde ser usada (%d tentativa(s)); cada resposta foi registrada no custo como uma imagem.',
                $attempts,
            ),
            $exception instanceof GeminiRateLimited => sprintf('A Gemini recusou por limite de uso (HTTP 429) em %d tentativa(s).', $attempts),
            $exception instanceof GeminiServerError => sprintf('A Gemini falhou ou não respondeu em %d tentativa(s).', $attempts),
            $exception instanceof GeminiAuthFailed => 'A Gemini recusou a chave da API: confira GEMINI_API_KEY no .env.',
            default => $thumbnail ? 'A Gemini recusou o pedido da arte da thumbnail.' : 'A Gemini recusou o pedido desta cena.',
        };

        return $message.' Detalhe: '.self::detail($exception->getMessage());
    }

    public static function unexpected(Throwable $exception, bool $thumbnail = false): string
    {
        return sprintf(
            'Erro inesperado ao gerar %s (%s): %s',
            $thumbnail ? 'a arte da thumbnail' : 'a imagem desta cena',
            class_basename($exception),
            self::detail($exception->getMessage()),
        );
    }

    /**
     * Message of a retryable failure while the job waits for the next attempt.
     */
    public static function retrying(GeminiException $exception, int $attempt, int $delaySeconds): string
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
