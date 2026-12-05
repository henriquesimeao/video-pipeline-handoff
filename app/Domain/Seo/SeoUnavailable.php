<?php

declare(strict_types=1);

namespace App\Domain\Seo;

use RuntimeException;

/**
 * The video's SEO cannot be built. The message is pt_BR and is shown on the `seo` step.
 *
 * {@see $waitsForAudio}: the audio is not complete yet — not a failure; the build runs again when the audio
 * completes (`VideoAudioCompleted`). Otherwise the revision itself cannot give chapters.
 */
final class SeoUnavailable extends RuntimeException
{
    public function __construct(string $message, public readonly bool $waitsForAudio)
    {
        parent::__construct($message);
    }

    public static function missingAudio(string $sceneId): self
    {
        return new self(sprintf(
            'Aguardando o áudio: a cena %s ainda não tem áudio com duração, e os capítulos dependem do áudio de todas as cenas.',
            $sceneId,
        ), true);
    }

    public static function audioInProgress(int $pendingSteps): self
    {
        return new self(sprintf(
            'Aguardando o áudio: %d cena(s) ainda em produção. O SEO é montado quando o áudio terminar.',
            $pendingSteps,
        ), true);
    }

    public static function noScenes(): self
    {
        return new self('A revisão deste vídeo não tem cenas: não há como montar os capítulos.', false);
    }
}
