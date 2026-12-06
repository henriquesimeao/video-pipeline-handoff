<?php

declare(strict_types=1);

namespace App\Domain\Render;

use RuntimeException;

/**
 * A change to an input of the render (audio, image, track) refused while the video's render is under way (T14f H1):
 * the scenes already rendered would no longer match the narration or the images. Nothing was changed.
 */
final class RenderInProgress extends RuntimeException
{
    public const string MESSAGE = 'Aguarde o render terminar.';

    public static function make(): self
    {
        return new self(self::MESSAGE);
    }
}
