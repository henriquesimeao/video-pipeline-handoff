<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini;

/**
 * An image sent to Gemini as an inline input part (`{"type": "image", "mime_type", "data"}`), e.g. the reference
 * sheet and set of a character (decision 104).
 */
final readonly class InputImage
{
    public const array MIME_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    public function __construct(
        public string $mimeType,
        #[\SensitiveParameter] public string $bytes,
    ) {}
}
