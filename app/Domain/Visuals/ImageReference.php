<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

/**
 * A reference image sent to Gemini with the prompt (decision 104): an approved image of a `reference` character (the
 * sheet, then the set), as `disk` + `path`, with its sha256 (part of the image's input hash) and MIME type.
 */
final readonly class ImageReference
{
    public function __construct(
        public string $role,
        public string $disk,
        public string $path,
        public string $sha256,
        public string $mime,
    ) {}
}
