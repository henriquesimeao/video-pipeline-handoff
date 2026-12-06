<?php

declare(strict_types=1);

namespace App\Domain\Characters;

use RuntimeException;

/**
 * A character image rule refused an operation. The message is pt_BR and safe to show in the panel or the console.
 */
final class CharacterImageException extends RuntimeException
{
    public static function tooLarge(int $bytes): self
    {
        return new self(sprintf(
            'A imagem tem %s MB; o máximo é %d MB.',
            number_format($bytes / 1_048_576, 1, ',', '.'),
            intdiv(CharacterImages::MAX_BYTES, 1_048_576),
        ));
    }

    public static function empty(): self
    {
        return new self('O arquivo da imagem está vazio.');
    }

    public static function unsupported(): self
    {
        return new self('Formato de imagem não aceito: envie PNG, JPEG ou WebP.');
    }

    public static function notWritten(): self
    {
        return new self('Não foi possível gravar a imagem no disco.');
    }

    public static function changedDuringImport(string $file): self
    {
        return new self(sprintf('O arquivo %s mudou durante a importação; rode de novo.', $file));
    }

    public static function approvedInUse(string $roleLabel): self
    {
        return new self(sprintf(
            'Esta é a imagem aprovada («%s») de um personagem usado por um canal: aprove outra opção antes de excluí-la.',
            $roleLabel,
        ));
    }
}
