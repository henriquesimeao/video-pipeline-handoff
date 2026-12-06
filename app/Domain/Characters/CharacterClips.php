<?php

declare(strict_types=1);

namespace App\Domain\Characters;

use App\Domain\Render\MediaProbe;
use App\Domain\Render\RendererClient;
use App\Domain\Render\RendererException;
use App\Domain\Render\RendererInvalidRequest;
use App\Enums\CharacterClipSource;
use App\Enums\CharacterKind;
use App\Models\Asset;
use App\Models\Character;
use App\Models\CharacterClip;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Rules for the clip bank of a `reference` character (decision 104), shared by the panel and
 * `pipeline:character-clips-import`.
 *
 * - Accepted: MP4, MOV or WebM (by extension) up to {@see MAX_BYTES}. The app image has no FFmpeg, so duration,
 *   frames, fps and size come from the render service's `POST /probe` (T18b): the file is first copied to a staging
 *   folder of disk {@see DISK} (`characters/<id>/clips-staging/…`, which the service reads as MEDIA_ROOT; no dot
 *   segments in the path), probed there, then moved to `characters/<character_id>/clips/<ulid>.<ext>`. A file without
 *   a video stream is refused.
 * - The same bytes (sha256) already in the character's bank → the existing row is returned, nothing is written.
 * - `codes` must be expression/gesture codes of the character (case-insensitive, stored in upper case, no repeats).
 * - {@see delete()} removes the row (locked, with the reference check, in one transaction); the file goes only when no
 *   asset (a video's character scene) and no other clip row point to it, so a rendered video keeps its clip.
 * - {@see cleanStaging()} (daily, `pipeline:clips-staging-clean`) removes the staging folders left behind.
 */
final readonly class CharacterClips
{
    public const string DISK = 'local';

    public const int MAX_BYTES = 500 * 1024 * 1024;

    /** Times a probe is repeated after the service answered 503 `busy` (so up to 4 calls). */
    public const int PROBE_BUSY_RETRIES = 3;

    /** Longest wait between two of those calls, whatever `Retry-After` says. */
    public const int PROBE_BUSY_MAX_WAIT_SECONDS = 10;

    /** Accepted extensions and the MIME type the media route serves them with. */
    public const array TYPES = ['mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm'];

    public function __construct(private RendererClient $renderer) {}

    public static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /**
     * The accepted extension of a file name (lower case), or null.
     */
    public static function extensionOf(string $name): ?string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return array_key_exists($extension, self::TYPES) ? $extension : null;
    }

    /**
     * Codes in upper case, without repeats, in the given order.
     *
     * @param  array<array-key, mixed>  $codes
     * @return list<string>
     *
     * @throws CharacterClipException when a code is not one of the character's
     */
    public function normaliseCodes(Character $character, array $codes): array
    {
        $known = $character->expressionCodes();
        $knownUpper = array_map(strtoupper(...), $known);
        $normalised = [];
        $unknown = [];

        foreach ($codes as $code) {
            if (! is_string($code) || trim($code) === '') {
                continue;
            }

            $upper = strtoupper(trim($code));

            if (! in_array($upper, $knownUpper, true)) {
                $unknown[] = $upper;
            } elseif (! in_array($upper, $normalised, true)) {
                $normalised[] = $upper;
            }
        }

        if ($unknown !== []) {
            throw CharacterClipException::unknownCodes(array_values(array_unique($unknown)), $known);
        }

        return $normalised;
    }

    /**
     * Adds a clip from a file on the local filesystem (an upload, a file of the import folder). When the character's
     * bank already has these bytes, returns that row unchanged (nothing written).
     *
     * @param  array<array-key, mixed>  $codes
     * @param  array<string, mixed>  $meta  extra meta (e.g. the cost ids of a generated clip)
     * @param  string|null  $stagingDirectory  staging folder of this upload on disk {@see DISK} (default: the shared
     *                                         `characters/<id>/clips-staging`); the caller removes it afterwards
     *
     * @throws CharacterClipException
     */
    public function add(
        Character $character,
        string $absolutePath,
        string $name,
        array $codes = [],
        ?string $label = null,
        bool $reusable = true,
        CharacterClipSource $source = CharacterClipSource::Upload,
        ?string $prompt = null,
        array $meta = [],
        ?string $stagingDirectory = null,
    ): CharacterClip {
        $this->assertReference($character);
        $extension = $this->assertFile($absolutePath, $name);
        $codes = $this->normaliseCodes($character, $codes);

        $sha256 = hash_file('sha256', $absolutePath);
        $existing = $sha256 === false ? null : $this->existing($character, $sha256);

        if ($existing !== null) {
            return $existing;
        }

        $staged = $this->stage($character, $absolutePath, $extension, $stagingDirectory);

        try {
            return $this->recordStaged($character, $staged, $codes, $label, $reusable, $source, $prompt, $meta);
        } finally {
            self::disk()->delete($staged->stagedPath);
        }
    }

    /**
     * Copies a file into the staging folder and probes it through the render service. The staged copy is removed when
     * anything fails.
     *
     * @param  string|null  $directory  staging folder on disk {@see DISK} (default `characters/<id>/clips-staging`)
     *
     * @throws CharacterClipException
     */
    public function stage(Character $character, string $absolutePath, string $extension, ?string $directory = null): StagedClip
    {
        $directory ??= sprintf('characters/%s/clips-staging', $character->getKey());
        $path = sprintf('%s/%s.%s', rtrim($directory, '/'), Str::lower((string) Str::ulid()), $extension);
        $disk = self::disk();

        $stream = @fopen($absolutePath, 'rb');
        if ($stream === false) {
            throw CharacterClipException::notWritten();
        }

        try {
            $written = $disk->writeStream($path, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (! $written) {
            throw CharacterClipException::notWritten();
        }

        try {
            $sha256 = hash_file('sha256', $disk->path($path));
            $bytes = (int) $disk->size($path);

            if ($sha256 === false || $bytes < 1) {
                throw CharacterClipException::notWritten();
            }

            return new StagedClip($path, $extension, $sha256, $bytes, $this->probe($path));
        } catch (Throwable $exception) {
            $disk->delete($path);

            throw $exception;
        }
    }

    /**
     * Records a staged clip, moving its file into place. When the bank already has these bytes, returns that row
     * (the staged copy stays for the caller to remove). On a rollback the caller removes the file at the row's `path`.
     *
     * @param  list<string>  $codes  already normalised ({@see normaliseCodes()})
     * @param  array<string, mixed>  $meta
     *
     * @throws CharacterClipException
     */
    public function recordStaged(
        Character $character,
        StagedClip $staged,
        array $codes,
        ?string $label = null,
        bool $reusable = true,
        CharacterClipSource $source = CharacterClipSource::Upload,
        ?string $prompt = null,
        array $meta = [],
    ): CharacterClip {
        $existing = $this->existing($character, $staged->sha256);
        if ($existing !== null) {
            return $existing;
        }

        $path = $this->pathFor($character, $staged->extension);

        if (! self::disk()->move($staged->stagedPath, $path)) {
            throw CharacterClipException::notWritten();
        }

        $probe = $staged->probe;

        try {
            return CharacterClip::query()->create([
                'character_id' => $character->getKey(),
                'disk' => self::DISK,
                'path' => $path,
                'duration_ms' => $probe->durationMs,
                'frames' => $probe->frames,
                'width' => $probe->width,
                'height' => $probe->height,
                'fps' => number_format($probe->fps, 3, '.', ''),
                'sha256' => $staged->sha256,
                'codes' => $codes,
                'label' => self::label($label),
                'reusable' => $reusable,
                'source' => $source,
                'prompt' => $prompt,
                'meta' => [
                    'codec' => $probe->codec,
                    'pix_fmt' => $probe->pixFmt,
                    'has_audio' => $probe->hasAudio,
                    'bytes' => $staged->bytes,
                    ...$meta,
                ],
            ]);
        } catch (Throwable $exception) {
            self::disk()->delete($path);

            if ($exception instanceof UniqueConstraintViolationException
                || ($exception instanceof QueryException && ($exception->errorInfo[1] ?? null) === 1062)) {
                $existing = $this->existing($character, $staged->sha256);

                if ($existing !== null) {
                    return $existing;
                }
            }

            throw $exception;
        }
    }

    /**
     * Changes the codes, label and «Reutilizável» of a clip.
     *
     * @param  array<array-key, mixed>  $codes
     *
     * @throws CharacterClipException when a code is not one of the character's
     */
    public function update(CharacterClip $clip, array $codes, ?string $label, bool $reusable): CharacterClip
    {
        $character = $clip->character;

        if ($character === null) {
            throw CharacterClipException::notReference();
        }

        $clip->forceFill([
            'codes' => $this->normaliseCodes($character, $codes),
            'label' => self::label($label),
            'reusable' => $reusable,
        ])->save();

        return $clip;
    }

    /**
     * Deletes the clip: the row is locked, deleted and checked for references in one transaction (so a character scene
     * choosing it at the same moment either attaches it first, and keeps the file, or finds it gone); the file is
     * removed after the commit only when no asset and no other clip row point to it.
     */
    public function delete(CharacterClip $clip): void
    {
        $remove = DB::transaction(function () use ($clip): bool {
            $locked = CharacterClip::query()->whereKey($clip->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return false;
            }

            $locked->delete();

            return Asset::query()->where('disk', $locked->disk)->where('path', $locked->path)->doesntExist()
                && CharacterClip::query()->where('disk', $locked->disk)->where('path', $locked->path)->doesntExist();
        });

        if ($remove) {
            Storage::disk($clip->disk)->delete($clip->path);
        }
    }

    /**
     * Removes the staging folders of uploads and imports that were left behind (a crashed request, a killed command):
     * the files of `characters/<id>/clips-staging` and the folders `characters/<id>/clips-staging-<ulid>` whose files
     * are all older than `$maxAgeSeconds` (a running upload keeps writing, so it is never touched).
     *
     * @return int number of files removed
     */
    public function cleanStaging(int $maxAgeSeconds = 86_400): int
    {
        $disk = self::disk();
        $limit = time() - $maxAgeSeconds;
        $removed = 0;

        foreach ($disk->directories('characters') as $characterDirectory) {
            foreach ($disk->directories($characterDirectory) as $directory) {
                $name = basename($directory);

                if ($name !== 'clips-staging' && ! str_starts_with($name, 'clips-staging-')) {
                    continue;
                }

                $files = $disk->allFiles($directory);
                $fresh = false;

                foreach ($files as $file) {
                    if ($disk->lastModified($file) >= $limit) {
                        $fresh = true;

                        continue;
                    }

                    $disk->delete($file);
                    $removed++;
                }

                // The legacy shared folder stays; a per-upload folder goes when nothing in it is recent.
                if ($name !== 'clips-staging' && ! $fresh && ($files !== [] || @filemtime($disk->path($directory)) < $limit)) {
                    $disk->deleteDirectory($directory);
                }
            }
        }

        return $removed;
    }

    /**
     * Where a clip of the character is stored: `characters/<character_id>/clips/<ulid>.<ext>`.
     */
    public function pathFor(Character $character, string $extension): string
    {
        return sprintf('characters/%s/clips/%s.%s', $character->getKey(), Str::lower((string) Str::ulid()), $extension);
    }

    /**
     * @throws CharacterClipException
     */
    public function assertReference(Character $character): void
    {
        if ($character->kind !== CharacterKind::Reference) {
            throw CharacterClipException::notReference();
        }
    }

    /**
     * The extension of an acceptable file.
     *
     * @throws CharacterClipException
     */
    public function assertFile(string $absolutePath, string $name): string
    {
        $extension = self::extensionOf($name);

        if ($extension === null) {
            throw CharacterClipException::unsupported($name);
        }

        $bytes = @filesize($absolutePath);

        if ($bytes === false || $bytes === 0) {
            throw CharacterClipException::empty();
        }

        if ($bytes > self::MAX_BYTES) {
            throw CharacterClipException::tooLarge($bytes);
        }

        return $extension;
    }

    public function existing(Character $character, string $sha256): ?CharacterClip
    {
        return CharacterClip::query()
            ->where('character_id', $character->getKey())
            ->where('sha256', $sha256)
            ->first();
    }

    /**
     * @throws CharacterClipException
     */
    private function probe(string $path): MediaProbe
    {
        $retries = 0;

        while (true) {
            try {
                return $this->renderer->probe($path);
            } catch (RendererInvalidRequest $exception) {
                throw CharacterClipException::invalidMedia($exception->getMessage());
            } catch (RendererException $exception) {
                // Every probe slot of the service is taken (503 `busy`): wait its `Retry-After` and ask again, up to
                // PROBE_BUSY_RETRIES times (T18h).
                if ($exception->isBusy()) {
                    if ($retries >= self::PROBE_BUSY_RETRIES) {
                        throw CharacterClipException::probeBusy();
                    }

                    $retries++;
                    Sleep::for(max(1, min($exception->retryAfterSeconds ?? 1, self::PROBE_BUSY_MAX_WAIT_SECONDS)))->seconds();

                    continue;
                }

                throw CharacterClipException::probeFailed($exception->getMessage());
            } catch (InvalidArgumentException $exception) {
                throw CharacterClipException::probeFailed($exception->getMessage());
            }
        }
    }

    private static function label(?string $label): ?string
    {
        return $label !== null && trim($label) !== '' ? mb_substr(trim($label), 0, 255) : null;
    }
}
