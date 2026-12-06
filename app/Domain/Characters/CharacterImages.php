<?php

declare(strict_types=1);

namespace App\Domain\Characters;

use App\Enums\CharacterImageRole;
use App\Enums\CharacterKind;
use App\Models\Character;
use App\Models\CharacterImage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Rules for the reference images of a character (decision 100), shared by the panel and `pipeline:character-import`.
 *
 * - Accepted: PNG, JPEG or WebP up to {@see MAX_BYTES}; width, height and MIME type are read from the bytes
 *   (`getimagesizefromstring`, never from the file name or the browser).
 * - Stored on disk {@see DISK} at `characters/<character_id>/<role>-<ulid>.<ext>`.
 * - The same bytes (sha256) already in the character → the existing row is returned and no file is written.
 * - {@see approve()} un-approves the other image of that role in the same transaction: at most one approved per role.
 * - {@see delete()} removes the row and the file; it refuses the approved sheet or set of a `reference` character used
 *   by a channel, including a soft-deleted one (it can be restored and would find its character not ready).
 * - {@see add()} with bytes the character already has under another role returns that row unchanged: callers compare
 *   the returned role with the requested one to tell the user.
 */
final class CharacterImages
{
    public const string DISK = 'local';

    public const int MAX_BYTES = 20 * 1024 * 1024;

    /** @var array<int, array{mime: string, extension: string}> */
    private const array TYPES = [
        IMAGETYPE_PNG => ['mime' => 'image/png', 'extension' => 'png'],
        IMAGETYPE_JPEG => ['mime' => 'image/jpeg', 'extension' => 'jpg'],
        IMAGETYPE_WEBP => ['mime' => 'image/webp', 'extension' => 'webp'],
    ];

    /**
     * Reads size, type and checksum of an image.
     *
     * @throws CharacterImageException when the bytes are empty, too large or not a PNG, JPEG or WebP image
     */
    public function inspect(string $bytes): CharacterImageFile
    {
        $length = strlen($bytes);

        if ($length === 0) {
            throw CharacterImageException::empty();
        }

        if ($length > self::MAX_BYTES) {
            throw CharacterImageException::tooLarge($length);
        }

        $info = @getimagesizefromstring($bytes);

        return $this->fileInfo($info, hash('sha256', $bytes), $length);
    }

    /**
     * Same as {@see inspect()} for a file on the local filesystem, without loading it in memory.
     *
     * @throws CharacterImageException
     */
    public function inspectPath(string $absolutePath): CharacterImageFile
    {
        $length = @filesize($absolutePath);

        if ($length === false || $length === 0) {
            throw CharacterImageException::empty();
        }

        if ($length > self::MAX_BYTES) {
            throw CharacterImageException::tooLarge($length);
        }

        $info = @getimagesize($absolutePath);
        $sha256 = hash_file('sha256', $absolutePath);

        return $this->fileInfo($info, $sha256 === false ? '' : $sha256, $length);
    }

    /**
     * Same as {@see inspectPath()} for a file already on disk {@see DISK} (e.g. a staged copy).
     *
     * @throws CharacterImageException
     */
    public function inspectStored(string $path): CharacterImageFile
    {
        return $this->inspectPath(Storage::disk(self::DISK)->path($path));
    }

    /**
     * @param  array<int|string, mixed>|false  $info  result of `getimagesize`
     *
     * @throws CharacterImageException
     */
    private function fileInfo(array|false $info, string $sha256, int $length): CharacterImageFile
    {
        $type = is_array($info) && is_int($info[2] ?? null) ? (self::TYPES[$info[2]] ?? null) : null;
        $width = is_array($info) && is_int($info[0] ?? null) ? $info[0] : 0;
        $height = is_array($info) && is_int($info[1] ?? null) ? $info[1] : 0;

        if ($type === null || $width < 1 || $height < 1 || $sha256 === '') {
            throw CharacterImageException::unsupported();
        }

        return new CharacterImageFile(
            width: $width,
            height: $height,
            mime: $type['mime'],
            extension: $type['extension'],
            sha256: $sha256,
            bytes: $length,
        );
    }

    /**
     * Stores an image for the character. When the character already has these bytes, returns that row unchanged.
     *
     * @throws CharacterImageException
     */
    public function add(Character $character, CharacterImageRole $role, string $bytes, ?string $label = null): CharacterImage
    {
        $file = $this->inspect($bytes);

        $existing = $this->existing($character, $file->sha256);
        if ($existing !== null) {
            return $existing;
        }

        $path = $this->pathFor($character, $role, $file);

        if (! $this->disk()->put($path, $bytes)) {
            throw CharacterImageException::notWritten();
        }

        return $this->record($character, $role, $file, $path, $label);
    }

    /**
     * Records an image whose bytes were already written to `$stagedPath` (same disk), moving the file into place.
     * Used by the folder import, which stages every file before its transaction. On a rollback the caller removes
     * the file at the returned row's `path`.
     *
     * @throws CharacterImageException
     */
    public function addStaged(
        Character $character,
        CharacterImageRole $role,
        string $stagedPath,
        CharacterImageFile $file,
        ?string $label = null,
    ): CharacterImage {
        $existing = $this->existing($character, $file->sha256);
        if ($existing !== null) {
            return $existing;
        }

        $path = $this->pathFor($character, $role, $file);

        if (! $this->disk()->move($stagedPath, $path)) {
            throw CharacterImageException::notWritten();
        }

        return $this->record($character, $role, $file, $path, $label);
    }

    /**
     * Marks the image approved and un-marks the other approved image of the same role, in one transaction.
     */
    public function approve(CharacterImage $image): CharacterImage
    {
        DB::transaction(function () use ($image): void {
            // Serialises approvals of one character, so two approvals of a role never both stay.
            Character::withTrashed()->whereKey($image->character_id)->lockForUpdate()->first();

            CharacterImage::query()
                ->where('character_id', $image->character_id)
                ->where('role', $image->role->value)
                ->where('approved', true)
                ->whereKeyNot($image->getKey())
                ->get()
                ->each(fn (CharacterImage $other): bool => $other->forceFill(['approved' => false])->save());

            $image->forceFill(['approved' => true])->save();
        });

        return $image;
    }

    /**
     * Deletes the image and its file.
     *
     * @throws CharacterImageException when it is the approved sheet or set of a `reference` character used by a channel
     */
    public function delete(CharacterImage $image): void
    {
        $character = $image->character;

        if (
            $image->approved
            && $image->role->isRequired()
            && $character?->kind === CharacterKind::Reference
            && $character->channels()->withTrashed()->exists()
        ) {
            throw CharacterImageException::approvedInUse($image->role->label());
        }

        $image->delete();

        $stillReferenced = CharacterImage::query()
            ->where('disk', $image->disk)
            ->where('path', $image->path)
            ->exists();

        if (! $stillReferenced) {
            Storage::disk($image->disk)->delete($image->path);
        }
    }

    /**
     * Where an image of the character is stored: `characters/<character_id>/<role>-<ulid>.<ext>`.
     */
    public function pathFor(Character $character, CharacterImageRole $role, CharacterImageFile $file): string
    {
        return sprintf(
            'characters/%s/%s-%s.%s',
            $character->getKey(),
            $role->value,
            Str::lower((string) Str::ulid()),
            $file->extension,
        );
    }

    public function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    private function existing(Character $character, string $sha256): ?CharacterImage
    {
        return CharacterImage::query()
            ->where('character_id', $character->getKey())
            ->where('sha256', $sha256)
            ->first();
    }

    /**
     * Creates the row for a file already at `$path`; the file is removed when the row cannot be created.
     */
    private function record(Character $character, CharacterImageRole $role, CharacterImageFile $file, string $path, ?string $label): CharacterImage
    {
        try {
            return CharacterImage::query()->create([
                'character_id' => $character->getKey(),
                'role' => $role,
                'disk' => self::DISK,
                'path' => $path,
                'width' => $file->width,
                'height' => $file->height,
                'mime' => $file->mime,
                'sha256' => $file->sha256,
                'approved' => false,
                'label' => $label !== null && trim($label) !== '' ? trim($label) : null,
            ]);
        } catch (Throwable $exception) {
            $this->disk()->delete($path);

            // The same bytes added concurrently: the other request's row wins.
            if ($exception instanceof UniqueConstraintViolationException || $this->isUniqueViolation($exception)) {
                $existing = $this->existing($character, $file->sha256);

                if ($existing !== null) {
                    return $existing;
                }
            }

            throw $exception;
        }
    }

    private function isUniqueViolation(Throwable $exception): bool
    {
        return $exception instanceof QueryException && ($exception->errorInfo[1] ?? null) === 1062;
    }
}
