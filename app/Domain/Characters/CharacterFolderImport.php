<?php

declare(strict_types=1);

namespace App\Domain\Characters;

use App\Enums\CharacterImageRole;
use App\Enums\CharacterKind;
use App\Models\Character;
use App\Models\CharacterImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Imports a character folder (decision 100, pattern of `docs/personagem/`) into a new or an existing `reference`
 * character. Used by `pipeline:character-import`.
 *
 * {@see plan()} reads the folder (one level, dot files ignored) and checks everything before any write:
 * - subfolders and symbolic links are listed as skipped (never read nor followed);
 * - files are classified by name ({@see CharacterFolderFile}); unrecognised ones are listed and skipped;
 * - files with the same bytes (sha256) become one image, approved when any of them is marked approved;
 * - with `--character`, bytes the character already has under another role are an error naming both roles;
 * - at most one approved image per role; exactly one approved sheet and one approved set, unless the existing target
 *   character already has an approved one of that role (the folder may then bring none). A portrait role with a
 *   single image and no «aprovad» in its name is approved;
 * - the bible (`biblia*.md`/`bible*.md`, UTF-8, at most {@see Character::MAX_BIBLE_BYTES}) is required for a new
 *   character; expressions and the prompt suffix are read from it ({@see CharacterBible}).
 *
 * {@see run()} stages the files under `characters/.staging-<ulid>/` and re-inspects every staged copy: a file whose
 * sha256, size or type differs from the plan (changed after the summary was shown) stops the run. Then, in one
 * transaction, it creates or updates the character and moves the files into place through {@see CharacterImages}.
 * On any failure (commit included) the moved files are removed and the transaction is rolled back; the staging
 * folder is always removed.
 */
final class CharacterFolderImport
{
    /** Each run stages its files in its own folder `characters/.staging-<ulid>/`, removed at the end. */
    public const string STAGING_PREFIX = 'characters/.staging-';

    public function __construct(private readonly CharacterImages $images) {}

    public function plan(string $directory, ?Character $target = null): CharacterImportPlan
    {
        $errors = [];
        $warnings = [];
        $skipped = [];
        $bibleFile = null;
        $bible = null;
        /** @var array<string, array{file: CharacterFolderFile, path: string, info: CharacterImageFile}> $imageFiles */
        $imageFiles = [];

        foreach ($this->listEntries($directory) as [$name, $notAFile]) {
            if ($notAFile !== null) {
                $skipped[] = ['file' => $name, 'reason' => $notAFile];

                continue;
            }

            $file = CharacterFolderFile::classify($name);
            $path = $directory.DIRECTORY_SEPARATOR.$name;

            if ($file->isBible) {
                if ($bibleFile !== null) {
                    $errors[] = sprintf('Mais de uma bíblia na pasta: %s e %s.', $bibleFile, $name);

                    continue;
                }

                $bibleFile = $name;
                $bible = $this->readBible($path, $name, $errors);

                continue;
            }

            if (! $file->isImage()) {
                $skipped[] = ['file' => $name, 'reason' => (string) $file->skipReason];

                continue;
            }

            try {
                $imageFiles[$name] = ['file' => $file, 'path' => $path, 'info' => $this->images->inspectPath($path)];
            } catch (CharacterImageException $exception) {
                $errors[] = sprintf('%s: %s', $name, $exception->getMessage());
            }
        }

        $images = $this->mergeDuplicates($imageFiles, $target, $errors);
        $this->checkApprovals($images, $target, $errors);

        $expressions = [];
        $promptSuffix = null;

        if ($bible !== null) {
            $parsed = CharacterBible::expressions($bible);
            $expressions = $parsed['expressions'];
            $warnings = [...$warnings, ...$parsed['warnings']];
            $promptSuffix = CharacterBible::promptSuffix($bible);

            if ($promptSuffix === null) {
                $warnings[] = 'Nenhum bloco de código sob um título «Final padrão» (ou «prompt suffix»): o final padrão dos prompts fica vazio.';
            }
        } elseif ($target === null) {
            $errors[] = 'Falta a bíblia do personagem (biblia*.md ou bible*.md).';
        }

        return new CharacterImportPlan(
            directory: $directory,
            images: $images,
            bibleFile: $bibleFile,
            bible: $bible,
            expressions: $expressions,
            promptSuffix: $promptSuffix,
            skipped: $skipped,
            errors: $errors,
            warnings: $warnings,
        );
    }

    /**
     * Writes the plan. `$target` null creates a new `reference` character named `$name`.
     *
     * @throws Throwable when writing fails (nothing is kept)
     */
    public function run(CharacterImportPlan $plan, ?Character $target, ?string $name = null): Character
    {
        if (! $plan->ok()) {
            throw new CharacterImageException('O plano de importação tem erros; nada foi gravado.');
        }

        $disk = $this->images->disk();
        $staging = self::STAGING_PREFIX.Str::lower((string) Str::ulid());
        /** @var list<string> $created */
        $created = [];
        $newCharacterId = null;

        try {
            $staged = $this->stage($plan, $staging);

            return DB::transaction(function () use ($plan, $target, $name, $staged, &$created, &$newCharacterId): Character {
                $character = $this->saveCharacter($plan, $target, $name);

                if ($target === null) {
                    $newCharacterId = (string) $character->getKey();
                }

                foreach ($plan->images as $index => $image) {
                    $row = $image->existingImageId !== null
                        ? CharacterImage::query()->findOrFail($image->existingImageId)
                        : $this->images->addStaged($character, $image->role, $staged[$index], $image->info, $image->label);

                    if ($row->wasRecentlyCreated) {
                        $created[] = $row->path;
                    }

                    if ($image->approved && ! $row->approved) {
                        $this->images->approve($row);
                    }
                }

                return $character->refresh();
            });
        } catch (Throwable $exception) {
            foreach ($created as $path) {
                $disk->delete($path);
            }

            // The new character was rolled back: its folder goes too.
            if ($newCharacterId !== null) {
                $disk->deleteDirectory('characters/'.$newCharacterId);
            }

            throw $exception;
        } finally {
            $disk->deleteDirectory($staging);
        }
    }

    /**
     * Entries of the folder (no recursion, dot files ignored), in natural order, each with the reason it is skipped
     * when it is not a regular file: subfolders are not read and symbolic links are never followed (a link could
     * point anywhere on the machine).
     *
     * @return list<array{0: string, 1: string|null}> [name, skip reason or null for a regular file]
     */
    private function listEntries(string $directory): array
    {
        $names = array_values(array_filter(
            scandir($directory) ?: [],
            fn (string $name): bool => ! str_starts_with($name, '.'),
        ));

        natcasesort($names);

        $entries = [];
        foreach ($names as $name) {
            $path = $directory.DIRECTORY_SEPARATOR.$name;

            $entries[] = [$name, match (true) {
                is_link($path) => 'é um link simbólico; links não são seguidos',
                is_dir($path) => 'é uma pasta; subpastas não são lidas',
                ! is_file($path) => 'não é um arquivo comum',
                default => null,
            }];
        }

        return $entries;
    }

    /**
     * @param  list<string>  $errors
     */
    private function readBible(string $path, string $name, array &$errors): ?string
    {
        $size = @filesize($path);

        // Checked before reading, so a huge file is never loaded (+3 bytes for a UTF-8 BOM, which is not text).
        if (is_int($size) && $size > Character::MAX_BIBLE_BYTES + 3) {
            $errors[] = sprintf('%s: %s', $name, Character::bibleSizeError($size));

            return null;
        }

        $text = @file_get_contents($path, length: Character::MAX_BIBLE_BYTES + 4);

        if (! is_string($text) || ! mb_check_encoding($text, 'UTF-8')) {
            $errors[] = sprintf('%s: a bíblia precisa ser um arquivo de texto UTF-8.', $name);

            return null;
        }

        $text = (string) preg_replace('/^\xEF\xBB\xBF/', '', $text);

        if (($sizeError = Character::bibleSizeError(strlen($text))) !== null) {
            $errors[] = sprintf('%s: %s', $name, $sizeError);

            return null;
        }

        if (trim($text) === '') {
            $errors[] = sprintf('%s: a bíblia está vazia.', $name);

            return null;
        }

        return $text;
    }

    /**
     * One entry per distinct sha256; approved when any duplicate is. The label comes from the first file whose name
     * is not «aprovad…» (e.g. «folha 1» rather than «folha aprovada»).
     *
     * @param  array<string, array{file: CharacterFolderFile, path: string, info: CharacterImageFile}>  $imageFiles
     * @param  list<string>  $errors
     * @return list<CharacterImportImage>
     */
    private function mergeDuplicates(array $imageFiles, ?Character $target, array &$errors): array
    {
        /** @var array<string, list<string>> $groups */
        $groups = [];
        foreach ($imageFiles as $name => $entry) {
            $groups[$entry['info']->sha256][] = $name;
        }

        /** @var array<string, CharacterImage> $existing sha256 => image of the target character */
        $existing = $target === null
            ? []
            : $target->images()->get(['id', 'sha256', 'role'])->keyBy('sha256')->all();

        $images = [];
        foreach ($groups as $sha256 => $names) {
            $first = $imageFiles[$names[0]];
            $roles = array_unique(array_map(fn (string $name): string => $imageFiles[$name]['file']->role->value ?? '', $names));

            if (count($roles) > 1) {
                $errors[] = sprintf('Arquivos com o mesmo conteúdo e papéis diferentes: %s.', implode(', ', $names));

                continue;
            }

            $role = $first['file']->role ?? CharacterImageRole::Sheet;
            $stored = $existing[$sha256] ?? null;

            // The same bytes cannot be two roles of one character (sha256 is unique per character).
            if ($stored !== null && $stored->role !== $role) {
                $errors[] = sprintf(
                    '%s: o personagem já tem esta imagem como «%s»; na pasta ela seria «%s». Renomeie o arquivo ou tire-o da pasta.',
                    implode(', ', $names),
                    $stored->role->label(),
                    $role->label(),
                );

                continue;
            }

            $labelSource = array_find($names, fn (string $name): bool => ! $imageFiles[$name]['file']->approvedByName) ?? $names[0];

            $images[] = new CharacterImportImage(
                file: $names[0],
                absolutePath: $first['path'],
                role: $role,
                info: $first['info'],
                label: $imageFiles[$labelSource]['file']->label,
                approved: array_any($names, fn (string $name): bool => $imageFiles[$name]['file']->approvedByName),
                duplicates: array_slice($names, 1),
                existingImageId: $stored === null ? null : (string) $stored->getKey(),
            );
        }

        return $images;
    }

    /**
     * @param  list<CharacterImportImage>  $images
     * @param  list<string>  $errors
     */
    private function checkApprovals(array $images, ?Character $target, array &$errors): void
    {
        foreach (CharacterImageRole::cases() as $role) {
            $ofRole = array_values(array_filter($images, fn (CharacterImportImage $image): bool => $image->role === $role));
            $approved = array_values(array_filter($ofRole, fn (CharacterImportImage $image): bool => $image->approved));

            if (count($approved) > 1) {
                $errors[] = sprintf(
                    'Mais de uma imagem aprovada para «%s»: %s. Deixe «aprovada» no nome de uma só.',
                    $role->label(),
                    implode(', ', array_map(fn (CharacterImportImage $image): string => $image->file, $approved)),
                );

                continue;
            }

            if ($approved !== []) {
                continue;
            }

            if (! $role->isRequired()) {
                // A single portrait of a role is the approved one.
                if (count($ofRole) === 1) {
                    $ofRole[0]->approved = true;
                }

                continue;
            }

            if ($target?->approvedImage($role) === null) {
                $errors[] = sprintf(
                    'Nenhuma imagem aprovada para «%s»: marque uma com «APROVADA» no nome (ex.: personagem-%s-APROVADA.png).',
                    $role->label(),
                    $role === CharacterImageRole::Sheet ? 'folha' : 'oficina',
                );
            }
        }
    }

    /**
     * Copies every new image into the staging folder.
     *
     * @return array<int, string> image index => staged path
     */
    private function stage(CharacterImportPlan $plan, string $staging): array
    {
        $disk = $this->images->disk();
        $staged = [];

        foreach ($plan->images as $index => $image) {
            if ($image->existingImageId !== null) {
                continue;
            }

            $path = sprintf('%s/%d.%s', $staging, $index, $image->info->extension);
            // A file removed since the plan was shown cannot be opened: it changed too.
            $stream = @fopen($image->absolutePath, 'rb');

            if ($stream === false) {
                throw CharacterImageException::changedDuringImport($image->file);
            }

            try {
                if (! $disk->writeStream($path, $stream)) {
                    throw CharacterImageException::notWritten();
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $staged[$index] = $path;

            // The folder file may have changed since the plan was shown: the staged copy must be what was confirmed.
            if (! $this->stagedMatches($path, $image->info)) {
                throw CharacterImageException::changedDuringImport($image->file);
            }
        }

        return $staged;
    }

    private function stagedMatches(string $stagedPath, CharacterImageFile $planned): bool
    {
        try {
            $staged = $this->images->inspectStored($stagedPath);
        } catch (CharacterImageException) {
            return false;
        }

        return $staged->sha256 === $planned->sha256
            && $staged->width === $planned->width
            && $staged->height === $planned->height
            && $staged->mime === $planned->mime;
    }

    private function saveCharacter(CharacterImportPlan $plan, ?Character $target, ?string $name): Character
    {
        $character = $target ?? new Character([
            'name' => (string) $name,
            'kind' => CharacterKind::Reference,
            'expressions' => [],
        ]);

        if ($plan->bible !== null) {
            $attributes = ['bible' => $plan->bible];

            // When updating, a bible without expressions or suffix keeps the stored ones.
            if ($target === null || $plan->expressions !== []) {
                $attributes['expressions'] = $plan->expressions;
            }

            if ($target === null || $plan->promptSuffix !== null) {
                $attributes['prompt_suffix'] = $plan->promptSuffix;
            }

            $character->fill($attributes);
        }

        $character->save();

        return $character;
    }
}
