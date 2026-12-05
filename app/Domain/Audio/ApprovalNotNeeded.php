<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use App\Domain\Production\VideoProduction;
use RuntimeException;

/**
 * An approval that is no longer needed (T09b M4): checked again under the approval lock
 * ({@see VideoProduction}), nothing is written. Typically a second submit of the same form ("já aprovado").
 * `resumed` tells whether the video was resumed anyway (extra credits approved for another video already cover this
 * one). The message is pt_BR.
 */
final class ApprovalNotNeeded extends RuntimeException
{
    public function __construct(string $message, public readonly bool $resumed = false)
    {
        parent::__construct($message);
    }

    public static function budget(): self
    {
        return new self('Já aprovado: nenhuma etapa deste vídeo está pausada pelo orçamento.');
    }

    public static function quota(): self
    {
        return new self('Já aprovado: nenhuma etapa deste vídeo está pausada pela cota de créditos.');
    }

    public static function quotaCovered(): self
    {
        return new self('Já aprovado: os créditos extras liberados neste ciclo já cobrem as etapas pausadas; o vídeo foi retomado.', true);
    }
}
