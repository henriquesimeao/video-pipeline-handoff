<?php

declare(strict_types=1);

namespace App\Domain\Render;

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
 */
final readonly class SceneCompositionWriter
{
    public const string DISK = 'local';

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
        $disk = self::disk();
        $final = self::compositionDir($videoId, $scene);
        $composition = new SceneComposition(
            id: $renderId,
            compositionDir: $final,
            output: self::outputPath($videoId, $scene),
            fps: $scene->fps,
            frames: $scene->frames(),
            variables: $scene->variables,
        );

        if ($disk->exists($final.'/index.html')) {
            return $composition;
        }

        $temporary = self::baseDir($videoId, $scene).'/composition.tmp-'.Str::lower((string) Str::ulid());

        try {
            $this->copyTemplate($disk, $scene, $temporary);
            $this->copyMedia($disk, $scene, $temporary);

            // Another job of the same scene may have finished first: its folder is identical (same input hash). A folder
            // without index.html is what a crash left half-written (rename never replaces a non-empty folder): remove it.
            if (! self::isReady($disk, $final)) {
                if ($disk->exists($final)) {
                    $disk->deleteDirectory($final);
                }

                if (! @rename($disk->path($temporary), $disk->path($final)) && ! self::isReady($disk, $final)) {
                    throw new RuntimeException("Cannot move the composition of scene {$scene->sceneId} into place.");
                }
            }
        } finally {
            if ($disk->exists($temporary)) {
                $disk->deleteDirectory($temporary);
            }
        }

        return $composition;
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
    private function copyTemplate(Filesystem $disk, PlannedScene $scene, string $directory): void
    {
        $files = $this->templates->files($scene->template);

        if (! isset($files['index.html'])) {
            throw ScenePlanException::unknownTemplate($scene->template);
        }

        foreach ($files as $target => $source) {
            $contents = @file_get_contents($source);

            if ($contents === false) {
                throw new RuntimeException("Cannot read the template file {$scene->template}/{$target}.");
            }

            if ($target === 'index.html') {
                $contents = self::withDuration($contents, $scene->durationSeconds(), $scene->template);
            }

            self::put($disk, "{$directory}/{$target}", $contents);
        }
    }

    private function copyMedia(Filesystem $disk, PlannedScene $scene, string $directory): void
    {
        foreach ($scene->media as $target => $file) {
            try {
                $stream = Storage::disk($file['disk'])->readStream($file['path']);
            } catch (Throwable) {
                $stream = null;
            }

            if (! is_resource($stream)) {
                throw new RuntimeException("Cannot read the media file {$target} of scene {$scene->sceneId}.");
            }

            try {
                if (! $disk->writeStream("{$directory}/{$target}", $stream)) {
                    throw new RuntimeException("Cannot write the media file {$target} of scene {$scene->sceneId}.");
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

    private static function put(Filesystem $disk, string $path, string $contents): void
    {
        if (! $disk->put($path, $contents)) {
            throw new RuntimeException("Cannot write {$path}.");
        }
    }
}
