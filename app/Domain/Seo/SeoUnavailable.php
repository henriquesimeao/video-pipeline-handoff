<?php

declare(strict_types=1);

namespace App\Domain\Seo;

use RuntimeException;

/**
 * The video's SEO cannot be built yet. The message is pt_BR and is shown on the `seo` step.
 */
final class SeoUnavailable extends RuntimeException
{
    public static function missingAudio(string $sceneId): self
    {
        return new self(sprintf(
            'A cena %s ainda não tem áudio com duração: os capítulos dependem do áudio de todas as cenas.',
            $sceneId,
        ));
    }

    public static function noScenes(): self
    {
        return new self('A revisão deste vídeo não tem cenas: não há como montar os capítulos.');
    }
}
