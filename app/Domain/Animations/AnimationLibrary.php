<?php

declare(strict_types=1);

namespace App\Domain\Animations;

use App\Enums\AnimationFormat;
use App\Models\Animation;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Writes the animation library (decision 107): keeps the file (`animations/<id>-<ulid8>.json|.lottie` on disk
 * `local`) and the row's file columns (`format`, `frames`, `fps`, `width`, `height`, `sha256`, `size_bytes`, read by
 * {@see AnimationFile}) in step. The panel goes through it, so the rules live here, not in the form.
 *
 * Every stored file gets a path of its own (a random suffix), so replacing a file never overwrites the one the row
 * points to: the new file is written first, the row is updated in a transaction, and only after the commit the old
 * file is removed. When the row cannot be saved, the new file is removed and the old file and row stay as they were.
 *
 * Replacing the file, or changing the key or the channel, is refused while an unpublished video uses the animation
 * ({@see AnimationInUseException}).
 */
final readonly class AnimationLibrary
{
    public const string DISK = 'local';

    public const string DIRECTORY = 'animations';

    public static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /**
     * Reads the file and adds the animation.
     *
     * @param  array{channel_id?: string|null, key: string, name: string, loopable?: bool, license?: string|null, source_url?: string|null, tags?: list<string>|null}  $attributes
     * @param  string  $path  the uploaded file on the local file system
     *
     * @throws AnimationFileException when the file is not an acceptable animation
     * @throws RuntimeException when the file cannot be stored
     */
    public function create(array $attributes, string $path): Animation
    {
        $file = AnimationFile::read($path);
        $animation = new Animation;
        $animation->id = (string) Str::uuid7();
        $stored = self::pathFor($animation, $file);
        $this->store($stored, $file);

        try {
            $animation->fill([
                'loopable' => false,
                ...$attributes,
                'disk' => self::DISK,
                'path' => $stored,
                ...self::columns($file),
            ])->save();
        } catch (Throwable $exception) {
            self::disk()->delete($stored);

            throw $exception;
        }

        return $animation;
    }

    /**
     * Replaces the file of an animation and re-reads its properties.
     *
     * @throws AnimationFileException when the file is not an acceptable animation
     * @throws AnimationInUseException when an unpublished video uses the animation
     * @throws RuntimeException when the file cannot be stored
     */
    public function replaceFile(Animation $animation, string $path): Animation
    {
        return $this->update($animation, [], $path);
    }

    /**
     * Updates the metadata and, with a file, replaces the animation's file in the same step: either everything is
     * saved or the old file and row stay untouched.
     *
     * @param  array<string, mixed>  $attributes  fillable attributes of the row (never the file columns)
     * @param  string|null  $path  a new file on the local file system, or null to keep the current one
     *
     * @throws AnimationFileException when the file is not an acceptable animation
     * @throws AnimationInUseException when a replacement, or a change of key or channel, hits a used animation
     * @throws RuntimeException when the file cannot be stored
     */
    public function update(Animation $animation, array $attributes, ?string $path = null): Animation
    {
        $original = $animation->getRawOriginal();
        $stored = null;
        $columns = [];

        if ($path !== null) {
            $file = AnimationFile::read($path);
            $animation->assertFileCanBeReplaced();
            $stored = self::pathFor($animation, $file);
            $this->store($stored, $file);
            $columns = ['disk' => self::DISK, 'path' => $stored, ...self::columns($file)];
        }

        try {
            DB::transaction(function () use ($animation, $attributes, $columns): void {
                $animation->fill([...$attributes, ...$columns])->save();
            });
        } catch (Throwable $exception) {
            if ($stored !== null) {
                self::disk()->delete($stored);
            }

            $animation->setRawAttributes($original, true);

            throw $exception;
        }

        if ($stored !== null && ($original['disk'] ?? null) === self::DISK && is_string($original['path'] ?? null) && $original['path'] !== $stored) {
            self::disk()->delete($original['path']);
        }

        return $animation;
    }

    /**
     * @return array{format: AnimationFormat, frames: int, fps: float, width: int, height: int, sha256: string, size_bytes: int}
     */
    private static function columns(AnimationFile $file): array
    {
        return [
            'format' => $file->format,
            'frames' => $file->frames,
            'fps' => $file->fps,
            'width' => $file->width,
            'height' => $file->height,
            'sha256' => $file->sha256,
            'size_bytes' => $file->bytes,
        ];
    }

    private static function pathFor(Animation $animation, AnimationFile $file): string
    {
        return sprintf(
            '%s/%s-%s.%s',
            self::DIRECTORY,
            $animation->getKey(),
            strtolower(substr((string) Str::ulid(), -8)),
            $file->format->extension(),
        );
    }

    /**
     * @throws RuntimeException
     */
    private function store(string $path, AnimationFile $file): void
    {
        if (! self::disk()->put($path, $file->contents)) {
            throw new RuntimeException("Cannot write the animation file {$path}.");
        }
    }
}
