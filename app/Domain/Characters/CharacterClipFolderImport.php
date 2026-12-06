<?php

declare(strict_types=1);

namespace App\Domain\Characters;

use App\Models\Character;
use App\Models\CharacterClip;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Imports a folder of clips into the bank of a `reference` character (decision 104). Used by
 * `pipeline:character-clips-import`.
 *
 * {@see plan()} reads the folder (one level, dot files ignored) and checks everything before any write:
 * - subfolders and symbolic links are listed as skipped (never read nor followed); files that are not MP4, MOV or
 *   WebM are listed as skipped; an empty or too large video is an error;
 * - the label comes from the file name (`C03-aponta-o-contrapeso.mp4` → «C03 aponta o contrapeso»);
 * - with `--codes-from-name`, every token of the name shaped like a code (`E1`, `g3`; tokens split on anything that
 *   is not a letter or digit) that the character has becomes a code of the clip; a code-shaped token the character
 *   does not have is a warning and is ignored (e.g. a clip number `C03`);
 * - files with the same bytes (sha256) become one clip (codes of all of them); bytes already in the bank are listed
 *   and not imported.
 *
 * {@see run()} copies every new file into its own staging folder (`characters/<id>/clips-staging-<ulid>/`), checks
 * that the copy still has the planned sha256 (else «mudou durante a importação», nothing kept), probes each copy
 * through the render service ({@see CharacterClips::stage()}), then creates every row in one transaction, moving the
 * files into place. On any failure the moved files are removed and the transaction is rolled back; the staging
 * folder is always removed.
 */
final readonly class CharacterClipFolderImport
{
    /** Shape of an expression/gesture code ({@see Character::EXPRESSION_CODE_PATTERN}). */
    private const string CODE_TOKEN = '/^[A-Z][0-9]{1,2}$/';

    public function __construct(private CharacterClips $clips) {}

    public function plan(string $directory, Character $character, bool $codesFromName = false): CharacterClipImportPlan
    {
        $errors = [];
        $warnings = [];
        $skipped = [];
        /** @var array<string, list<array{name: string, path: string, extension: string, bytes: int, codes: list<string>}>> $groups */
        $groups = [];
        $known = array_map(strtoupper(...), $character->expressionCodes());

        foreach ($this->listEntries($directory) as [$name, $notAFile]) {
            if ($notAFile !== null) {
                $skipped[] = ['file' => $name, 'reason' => $notAFile];

                continue;
            }

            $path = $directory.DIRECTORY_SEPARATOR.$name;
            $extension = CharacterClips::extensionOf($name);

            if ($extension === null) {
                $skipped[] = ['file' => $name, 'reason' => 'não é um vídeo MP4, MOV ou WebM'];

                continue;
            }

            try {
                $this->clips->assertFile($path, $name);
            } catch (CharacterClipException $exception) {
                $errors[] = sprintf('%s: %s', $name, $exception->getMessage());

                continue;
            }

            $sha256 = hash_file('sha256', $path);
            if ($sha256 === false) {
                $errors[] = sprintf('%s: não foi possível ler o arquivo.', $name);

                continue;
            }

            $codes = [];
            if ($codesFromName) {
                foreach (self::codeTokens($name) as $token) {
                    if (in_array($token, $known, true)) {
                        $codes[] = $token;
                    } else {
                        $warnings[] = sprintf('%s: «%s» não é código do personagem; ignorado.', $name, $token);
                    }
                }
            }

            $groups[$sha256][] = [
                'name' => $name,
                'path' => $path,
                'extension' => $extension,
                'bytes' => (int) filesize($path),
                'codes' => array_values(array_unique($codes)),
            ];
        }

        /** @var array<string, CharacterClip> $existing */
        $existing = $character->clips()->get(['id', 'sha256'])->keyBy('sha256')->all();
        $planned = [];

        foreach ($groups as $sha256 => $files) {
            $first = $files[0];
            $codes = array_values(array_unique(array_merge(...array_map(static fn (array $file): array => $file['codes'], $files))));

            $planned[] = new CharacterClipImportFile(
                file: $first['name'],
                absolutePath: $first['path'],
                extension: $first['extension'],
                sha256: $sha256,
                bytes: $first['bytes'],
                label: self::label($first['name']),
                codes: $codes,
                duplicates: array_map(static fn (array $file): string => $file['name'], array_slice($files, 1)),
                existingClipId: isset($existing[$sha256]) ? (string) $existing[$sha256]->getKey() : null,
            );
        }

        return new CharacterClipImportPlan($directory, $planned, $skipped, $errors, $warnings);
    }

    /**
     * Writes the plan's new clips.
     *
     * @return list<CharacterClip> the clips created
     *
     * @throws Throwable when anything fails (nothing is kept)
     */
    public function run(CharacterClipImportPlan $plan, Character $character): array
    {
        if (! $plan->ok()) {
            throw new CharacterClipException('O plano de importação tem erros; nada foi gravado.');
        }

        $this->clips->assertReference($character);
        $disk = CharacterClips::disk();
        $staging = sprintf('characters/%s/clips-staging-%s', $character->getKey(), Str::lower((string) Str::ulid()));
        /** @var list<string> $moved */
        $moved = [];

        try {
            /** @var list<array{file: CharacterClipImportFile, staged: StagedClip}> $staged */
            $staged = [];
            foreach ($plan->newClips() as $clip) {
                if (! is_file($clip->absolutePath) || is_link($clip->absolutePath)) {
                    throw CharacterClipException::changed($clip->file);
                }

                $copy = $this->clips->stage($character, $clip->absolutePath, $clip->extension, $staging);

                // The folder file may have changed since the plan was shown: the staged copy must be what was confirmed.
                if ($copy->sha256 !== $clip->sha256) {
                    throw CharacterClipException::changed($clip->file);
                }

                $staged[] = ['file' => $clip, 'staged' => $copy];
            }

            return DB::transaction(function () use ($character, $staged, &$moved): array {
                $created = [];

                foreach ($staged as ['file' => $file, 'staged' => $copy]) {
                    $row = $this->clips->recordStaged($character, $copy, $file->codes, $file->label);

                    if ($row->wasRecentlyCreated) {
                        $moved[] = $row->path;
                        $created[] = $row;
                    }
                }

                return $created;
            });
        } catch (Throwable $exception) {
            foreach ($moved as $path) {
                $disk->delete($path);
            }

            throw $exception;
        } finally {
            $disk->deleteDirectory($staging);
        }
    }

    /**
     * Code-shaped tokens of a file name, in upper case and in order (`c03_G1-e2.mp4` → `C03`, `G1`, `E2`).
     *
     * @return list<string>
     */
    public static function codeTokens(string $name): array
    {
        $tokens = preg_split('/[^A-Za-z0-9]+/', pathinfo($name, PATHINFO_FILENAME), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter(
            array_map(strtoupper(...), $tokens),
            static fn (string $token): bool => preg_match(self::CODE_TOKEN, $token) === 1,
        )));
    }

    /**
     * Label from a file name: the name without extension, `-`/`_` as spaces (`C03-aponta_o-contrapeso.mp4` →
     * «C03 aponta o contrapeso»).
     */
    public static function label(string $name): string
    {
        $label = trim((string) preg_replace('/[\s_-]+/u', ' ', pathinfo($name, PATHINFO_FILENAME)));

        return mb_substr($label === '' ? $name : $label, 0, 255);
    }

    /**
     * Entries of the folder (no recursion, dot files ignored), in natural order, each with the reason it is skipped
     * when it is not a regular file (subfolders are not read; symbolic links are never followed).
     *
     * @return list<array{0: string, 1: string|null}>
     */
    private function listEntries(string $directory): array
    {
        $names = array_values(array_filter(
            scandir($directory) ?: [],
            static fn (string $name): bool => ! str_starts_with($name, '.'),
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
}
