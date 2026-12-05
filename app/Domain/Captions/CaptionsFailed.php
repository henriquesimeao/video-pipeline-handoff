<?php

declare(strict_types=1);

namespace App\Domain\Captions;

use RuntimeException;
use Throwable;

/**
 * The captions of a video cannot be built from its current files. The message is pt_BR and is shown on the
 * video's `captions` step; the fix is to (re)generate the scene's audio.
 */
final class CaptionsFailed extends RuntimeException
{
    public static function noScenes(): self
    {
        return new self('A revisão do roteiro não tem cenas; não há legendas para gerar.');
    }

    public static function missingAlignment(string $sceneId): self
    {
        return new self("A cena «{$sceneId}» não tem arquivo de alinhamento: gere o áudio da cena antes das legendas.");
    }

    public static function missingFile(string $sceneId): self
    {
        return new self("O arquivo de alinhamento da cena «{$sceneId}» não está no disco: refaça o áudio da cena.");
    }

    public static function invalidFile(string $sceneId, InvalidSceneAlignment $exception): self
    {
        return new self(
            "O arquivo de alinhamento da cena «{$sceneId}» é inválido ({$exception->reason}): refaça o áudio da cena.",
            previous: $exception,
        );
    }

    public static function sceneMismatch(string $sceneId, string $fileSceneId): self
    {
        return new self(
            "O arquivo de alinhamento da cena «{$sceneId}» pertence à cena «{$fileSceneId}»: refaça o áudio da cena.",
        );
    }

    public static function writeFailed(string $fileName, ?Throwable $previous = null): self
    {
        return new self(
            "Não foi possível gravar o arquivo de legendas «{$fileName}» no disco; as legendas anteriores foram mantidas. "
            .'Verifique o espaço em disco e tente de novo.',
            previous: $previous,
        );
    }
}
