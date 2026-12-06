<?php

declare(strict_types=1);

namespace App\Domain\Characters;

/**
 * What `pipeline:character-import` will do with a folder, computed before anything is written.
 * Nothing is written when `errors` is not empty.
 */
final readonly class CharacterImportPlan
{
    /**
     * @param  list<CharacterImportImage>  $images
     * @param  list<array{file: string, reason: string}>  $skipped
     * @param  list<array{code: string, description: string}>  $expressions
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     */
    public function __construct(
        public string $directory,
        public array $images,
        public ?string $bibleFile,
        public ?string $bible,
        public array $expressions,
        public ?string $promptSuffix,
        public array $skipped,
        public array $errors,
        public array $warnings,
    ) {}

    public function ok(): bool
    {
        return $this->errors === [];
    }
}
