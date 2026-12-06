<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Enums\Renderer as RendererName;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Writes the composition folder of a planned scene on the media volume (disk `local`, the render service's
 * MEDIA_ROOT), as the template contract asks (renderer/templates/hyperframes/README.md, "Scene folder"):
 *
 * ```
 * renders/<video_id>/scenes/<scene_id>/<input_hash>/composition/
 *   index.html   the template's landscape/index.html with the root data-duration set to the scene length
 *   …            the other files of <key>/landscape/
 *   _shared/     copy of the templates' _shared/
 *   media/…      the scene's files (image, logo)
 * renders/<video_id>/scenes/<scene_id>/<input_hash>/scene.mp4   (written by the service)
 * ```
 *
 * The folder is content-addressed by the input hash: when it exists it is complete and is used as is. It is built in
 * a temporary sibling folder and renamed into place, so a crash never leaves a half-written composition. Files are
 * copied, never linked (the service refuses symbolic links).
 *
 * HyperFrames reads the root `data-duration` from the static HTML (T14a README), so it is written into the copied
 * `index.html`: the template must have exactly one `data-duration="…"` attribute, else {@see ScenePlanException}.
 *
 * A Remotion scene (decision 102, T16a §3) gets the same folder with only `media/…` (same copies and checksums): its
 * compositions are bundled in the renderer image ({@see writeMediaFolder()}).
 */
final readonly class SceneCompositionWriter
{
    public const string DISK = 'local';

    public const string MEDIA = 'media';

    private const string DURATION_PATTERN = '/\bdata-duration="[^"]*"/';

    public function __construct(private HyperFramesTemplates $templates) {}

    public static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    public static function baseDir(string $videoId, PlannedScene $scene): string
    {
        return "renders/{$videoId}/scenes/{$scene->sceneId}/{$scene->inputHash}";
    }

    public static function compositionDir(string $videoId, PlannedScene $scene): string
    {
        return self::baseDir($videoId, $scene).'/composition';
    }

    public static function outputPath(string $videoId, PlannedScene $scene): string
    {
        return self::baseDir($videoId, $scene).'/scene.mp4';
    }

    /**
     * Writes the folder when it does not exist yet and returns the composition to submit.
     *
     * @throws ScenePlanException when the template's `data-duration` is not exactly one attribute
     * @throws RuntimeException when a file cannot be read or written
     */
    public function write(string $videoId, PlannedScene $scene, string $renderId): SceneComposition
    {
        $composition = new SceneComposition(
            id: $renderId,
            compositionDir: self::compositionDir($videoId, $scene),
            output: self::outputPath($videoId, $scene),
            fps: $scene->fps,
            frames: $scene->frames(),
            variables: $scene->variables,
            template: $scene->template,
        );

        if ($scene->engine === RendererName::Remotion) {
            $this->writeMediaFolder($composition->compositionDir, $scene->media, "scene {$scene->sceneId}");
        } else {
            $this->writeFolder($scene->template, $composition->compositionDir, $scene->media, $scene->durationSeconds(), "scene {$scene->sceneId}");
        }

        return $composition;
    }

    /**
     * The composition folder of a Remotion scene (T16a §3): only `media/…` (the compositions are bundled in the
     * renderer image). Content-addressed and built like {@see writeFolder()}; `media/` always exists in it (empty for
     * a scene without image or logo), and is what marks it complete.
     *
     * @param  array<string, array{disk: string, path: string, checksum?: string}>  $media
     *
     * @throws RuntimeException when a file cannot be read or written
     */
    public function writeMediaFolder(string $final, array $media, string $label): void
    {
        $disk = self::disk();

        if (self::isMediaReady($disk, $final)) {
            return;
        }

        $temporary = $final.'.tmp-'.Str::lower((string) Str::ulid());

        try {
            if (! $disk->makeDirectory($temporary.'/'.self::MEDIA)) {
                throw new RuntimeException("Cannot create the composition of {$label}.");
            }
            $this->copyMedia($disk, $media, $label, $temporary);

            if (! self::isMediaReady($disk, $final)) {
                if ($disk->exists($final)) {
                    $disk->deleteDirectory($final);
                }

                if (! @rename($disk->path($temporary), $disk->path($final)) && ! self::isMediaReady($disk, $final)) {
                    throw new RuntimeException("Cannot move the composition of {$label} into place.");
                }
            }
        } finally {
            if ($disk->exists($temporary)) {
                $disk->deleteDirectory($temporary);
            }
        }
    }

    /**
     * Writes a content-addressed composition folder (`$final`, on disk `local`) when it does not exist yet: the files
     * of `<template>/landscape/` with the root `data-duration` set to `$durationSeconds`, `_shared/`, and `$media`
     * (path inside the folder → file to copy). Built in a temporary sibling folder and renamed into place. Also used
     * for the thumbnail composition (T15).
     *
     * @param  array<string, array{disk: string, path: string, checksum?: string}>  $media
     * @param  string  $label  what the folder is for, in error messages (e.g. `scene s001`)
     *
     * @throws ScenePlanException when the template is unknown or its `data-duration` is not exactly one attribute
     * @throws RuntimeException when a file cannot be read or written
     */
    public function writeFolder(string $template, string $final, array $media, string $durationSeconds, string $label): void
    {
        $disk = self::disk();

        if ($disk->exists($final.'/index.html')) {
            return;
        }

        $temporary = $final.'.tmp-'.Str::lower((string) Str::ulid());

        try {
            $this->copyTemplate($disk, $template, $durationSeconds, $temporary);
            $this->copyMedia($disk, $media, $label, $temporary);

            // Another job of the same inputs may have finished first: its folder is identical (same hash). A folder
            // without index.html is what a crash left half-written (rename never replaces a non-empty folder): remove it.
            if (! self::isReady($disk, $final)) {
                if ($disk->exists($final)) {
                    $disk->deleteDirectory($final);
                }

                if (! @rename($disk->path($temporary), $disk->path($final)) && ! self::isReady($disk, $final)) {
                    throw new RuntimeException("Cannot move the composition of {$label} into place.");
                }
            }
        } finally {
            if ($disk->exists($temporary)) {
                $disk->deleteDirectory($temporary);
            }
        }
    }

    /**
     * The template's `index.html` with its single root `data-duration` set to `$seconds`.
     *
     * @throws ScenePlanException
     */
    public static function withDuration(string $html, string $seconds, string $template): string
    {
        $matches = preg_match_all(self::DURATION_PATTERN, $html);

        if ($matches !== 1) {
            throw new ScenePlanException(sprintf(
                'O template %s precisa ter exatamente um atributo data-duration (encontrado(s): %d).',
                $template,
                (int) $matches,
            ));
        }

        return (string) preg_replace(self::DURATION_PATTERN, 'data-duration="'.$seconds.'"', $html, 1);
    }

    /**
     * @throws ScenePlanException
     */
    private function copyTemplate(Filesystem $disk, string $template, string $durationSeconds, string $directory): void
    {
        $files = $this->templates->files($template);

        if (! isset($files['index.html'])) {
            throw ScenePlanException::unknownTemplate($template);
        }

        foreach ($files as $target => $source) {
            $contents = @file_get_contents($source);

            if ($contents === false) {
                throw new RuntimeException("Cannot read the template file {$template}/{$target}.");
            }

            if ($target === 'index.html') {
                $contents = self::withDuration($contents, $durationSeconds, $template);
            }

            self::put($disk, "{$directory}/{$target}", $contents);
        }
    }

    /**
     * @param  array<string, array{disk: string, path: string, checksum?: string}>  $media
     */
    private function copyMedia(Filesystem $disk, array $media, string $label, string $directory): void
    {
        foreach ($media as $target => $file) {
            try {
                $stream = Storage::disk($file['disk'])->readStream($file['path']);
            } catch (Throwable) {
                $stream = null;
            }

            if (! is_resource($stream)) {
                throw new RuntimeException("Cannot read the media file {$target} of {$label}.");
            }

            try {
                if (! $disk->writeStream("{$directory}/{$target}", $stream)) {
                    throw new RuntimeException("Cannot write the media file {$target} of {$label}.");
                }
            } finally {
                // The adapter may have closed it already.
                if (get_resource_type($stream) === 'stream') {
                    fclose($stream);
                }
            }
        }
    }

    /**
     * Whether the composition folder is in place (the file system can change between two calls).
     *
     * @phpstan-impure
     */
    private static function isReady(Filesystem $disk, string $directory): bool
    {
        return $disk->exists($directory.'/index.html');
    }

    /**
     * Whether a Remotion composition folder is in place.
     *
     * @phpstan-impure
     */
    private static function isMediaReady(Filesystem $disk, string $directory): bool
    {
        return is_dir($disk->path($directory.'/'.self::MEDIA));
    }

    private static function put(Filesystem $disk, string $path, string $contents): void
    {
        if (! $disk->put($path, $contents)) {
            throw new RuntimeException("Cannot write {$path}.");
        }
    }
}
