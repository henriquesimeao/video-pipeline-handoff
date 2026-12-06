<?php

declare(strict_types=1);

namespace App\Domain\Characters;

use App\Enums\CharacterImageRole;

/**
 * One image to import from a character folder: the unique bytes (duplicates by sha256 merged), from the first file.
 */
final class CharacterImportImage
{
    /**
     * @param  list<string>  $duplicates  other file names with the same bytes
     */
    public function __construct(
        public readonly string $file,
        public readonly string $absolutePath,
        public readonly CharacterImageRole $role,
        public readonly CharacterImageFile $info,
        public readonly ?string $label,
        public bool $approved,
        public readonly array $duplicates = [],
        /** Id of the target character's image with the same bytes, when updating with `--character`. */
        public readonly ?string $existingImageId = null,
    ) {}
}
