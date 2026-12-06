<?php

declare(strict_types=1);

namespace App\Domain\Render;

use RuntimeException;

/**
 * «Renderizar», «Renderizar também com…» or «Tornar oficial» refused (pt_BR reasons): steps not done, renderer or
 * engine unavailable, no official final to compare with, a render already running… Nothing was changed.
 */
final class RenderBlocked extends RuntimeException
{
    /**
     * @param  list<string>  $reasons
     */
    public function __construct(public readonly array $reasons)
    {
        parent::__construct(implode(' ', $reasons));
    }

    public static function alreadyStarting(): self
    {
        return new self(['O render deste vídeo já está sendo iniciado agora (clique duplo?): nada foi alterado.']);
    }
}
