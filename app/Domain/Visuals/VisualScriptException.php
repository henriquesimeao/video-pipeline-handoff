<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use RuntimeException;

/**
 * The video cannot be mapped to the scenes of its revision (e.g. its `short_key` is not in the payload's `shorts[]`).
 * The message is pt_BR, shown on the step or by the caller of {@see VisualProduction::start()}.
 */
final class VisualScriptException extends RuntimeException
{
    public static function unknownShort(string $shortKey): self
    {
        return new self(sprintf(
            'O Short «%s» não existe em shorts[] da revisão deste vídeo: não há como saber quais cenas ele usa.',
            $shortKey,
        ));
    }
}
