<?php

declare(strict_types=1);

namespace App\Domain\Animations;

use RuntimeException;

/**
 * An animation file cannot enter the library (pt_BR message, shown on the upload field): not Lottie, too big, a broken
 * dotLottie zip, external assets, expressions…
 */
final class AnimationFileException extends RuntimeException
{
    public static function unreadable(): self
    {
        return new self('Não foi possível ler o arquivo enviado.');
    }

    public static function tooBig(int $bytes, int $limit): self
    {
        return new self(sprintf(
            'O arquivo tem %s MB; o máximo é %s MB.',
            number_format($bytes / 1_048_576, 1, ',', '.'),
            number_format($limit / 1_048_576, 0, ',', '.'),
        ));
    }

    public static function notLottie(string $reason): self
    {
        return new self('O arquivo não é uma animação Lottie válida: '.rtrim($reason, '.').'.');
    }

    public static function badArchive(string $reason): self
    {
        return new self('O arquivo dotLottie é inválido: '.rtrim($reason, '.').'.');
    }

    public static function unsupported(string $reason): self
    {
        return new self('A animação usa um recurso que a biblioteca não aceita: '.rtrim($reason, '.').'.');
    }
}
