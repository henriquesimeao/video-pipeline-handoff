<?php

declare(strict_types=1);

namespace App\Domain\Characters;

/**
 * Facts read from the bytes of a character image before it is stored.
 */
final readonly class CharacterImageFile
{
    public function __construct(
        public int $width,
        public int $height,
        /** Full MIME type: `image/png`, `image/jpeg` or `image/webp`. */
        public string $mime,
        /** File extension written on disk: `png`, `jpg` or `webp`. */
        public string $extension,
        public string $sha256,
        public int $bytes,
    ) {}
}
