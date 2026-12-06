<?php

declare(strict_types=1);

namespace App\Domain\Characters;

/**
 * One clip of a folder import ({@see CharacterClipFolderImport::plan()}): the first file with these bytes, its
 * label (from the file name), the codes read from the name (only with `--codes-from-name`), the other files with
 * the same bytes, and the bank clip that already has them (nothing is imported then).
 */
final readonly class CharacterClipImportFile
{
    /**
     * @param  list<string>  $codes
     * @param  list<string>  $duplicates
     */
    public function __construct(
        public string $file,
        public string $absolutePath,
        public string $extension,
        public string $sha256,
        public int $bytes,
        public string $label,
        public array $codes,
        public array $duplicates,
        public ?string $existingClipId,
    ) {}
}
