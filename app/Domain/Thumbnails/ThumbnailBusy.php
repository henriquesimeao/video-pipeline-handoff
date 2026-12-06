<?php

declare(strict_types=1);

namespace App\Domain\Thumbnails;

use RuntimeException;

/**
 * A thumbnail action refused because a job of the step is queued, running or composing (nothing changed). The message
 * is pt_BR, for a notification.
 */
final class ThumbnailBusy extends RuntimeException
{
    public const string MESSAGE = 'A thumbnail deste vídeo já está sendo gerada ou composta: aguarde terminar.';

    public static function make(): self
    {
        return new self(self::MESSAGE);
    }
}
