<?php

declare(strict_types=1);

namespace App\Domain\Characters;

/**
 * What a clip folder import will do ({@see CharacterClipFolderImport::plan()}); nothing is written while it has errors.
 */
final readonly class CharacterClipImportPlan
{
    /**
     * @param  list<CharacterClipImportFile>  $clips
     * @param  list<array{file: string, reason: string}>  $skipped
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     */
    public function __construct(
        public string $directory,
        public array $clips,
        public array $skipped,
        public array $errors,
        public array $warnings,
    ) {}

    public function ok(): bool
    {
        return $this->errors === [];
    }

    /**
     * Clips that are not in the bank yet.
     *
     * @return list<CharacterClipImportFile>
     */
    public function newClips(): array
    {
        return array_values(array_filter($this->clips, static fn (CharacterClipImportFile $clip): bool => $clip->existingClipId === null));
    }
}
