<?php

declare(strict_types=1);

namespace App\Domain\Animations\Pilot;

use App\Domain\Render\HyperFramesTemplates;
use App\Domain\Render\SceneCompositionWriter;
use App\Domain\Render\ScenePlanException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Writes the composition of one pilot attempt on the `local` disk (the renderer's MEDIA_ROOT):
 *
 * ```
 * pilot/animations/<video_id>/<scene_id>/<run>/<attempt>/
 *   composition/index.html   the generated page, root data-duration set to the scene length
 *   composition/guard.js     the network guard of the renderer's generated_animation folder (T23b)
 *   composition/_shared/…    the templates' _shared/ (scene.css, scene.js)
 *   composition/media/…      the channel logo, when it has one
 *   snapshots/               the stills (written by the service)
 *   scene.mp4                the render (written by the service)
 * ```
 *
 * The composition folder holds only the files the renderer allows (index.html, guard.js, _shared/, media/): the
 * stills and the MP4 go next to it. `<run>` keeps the attempts of two runs of the same scene apart.
 */
final readonly class AnimationPilotFolder
{
    public const string DISK = SceneCompositionWriter::DISK;

    public function __construct(private HyperFramesTemplates $templates) {}

    public static function runDir(AnimationScene $scene, string $run): string
    {
        return sprintf('pilot/animations/%s/%s/%s', $scene->video->getKey(), $scene->sceneId, $run);
    }

    public static function attemptDir(string $runDir, int $attempt): string
    {
        return "{$runDir}/{$attempt}";
    }

    public static function compositionDir(string $runDir, int $attempt): string
    {
        return self::attemptDir($runDir, $attempt).'/composition';
    }

    public static function snapshotsDir(string $runDir, int $attempt): string
    {
        return self::attemptDir($runDir, $attempt).'/snapshots';
    }

    public static function outputPath(string $runDir, int $attempt): string
    {
        return self::attemptDir($runDir, $attempt).'/scene.mp4';
    }

    /**
     * Path of the renderer's network guard as the app container sees it.
     */
    public function guardSource(): string
    {
        return $this->templates->root().'/'.GeneratedPage::TEMPLATE_KEY.'/'.HyperFramesTemplates::ORIENTATION.'/'.GeneratedPage::GUARD_FILE;
    }

    /**
     * Fails before any paid call when the renderer templates have no guard.js (an image older than T23b).
     *
     * @throws AnimationPilotException
     */
    public function assertReady(): void
    {
        if (! is_file($this->guardSource())) {
            throw new AnimationPilotException(sprintf(
                'Os templates do renderer não têm %s (T23b): atualize o renderer antes do piloto.',
                GeneratedPage::TEMPLATE_KEY.'/'.HyperFramesTemplates::ORIENTATION.'/'.GeneratedPage::GUARD_FILE,
            ));
        }
    }

    /**
     * Writes the attempt's composition folder and returns its path (relative to the disk).
     *
     * The duration is written like the renderer's `templates.mjs` `setCompositionDuration()` does: the single match of
     * `/\bdata-duration="[^"]*"/` is replaced by `data-duration="<n / fps, at most 6 decimals>"`. For that the whole
     * file must hold exactly one `data-duration` and one `data-composition-id` (any case, comments and scripts
     * included, {@see GeneratedPage::durationIssue()}) and the duration must be written with double quotes. Otherwise
     * it goes back to Claude as the renderer's rule `root_duration`, and nothing is written.
     *
     * @throws PageRejected when the page breaks that rule
     * @throws AnimationPilotException when a file cannot be read or written
     */
    public function write(AnimationScene $scene, string $runDir, int $attempt, string $html): string
    {
        $this->assertReady();

        $issue = GeneratedPage::durationIssue($html);
        if ($issue !== null) {
            throw new PageRejected([$issue]);
        }

        $disk = Storage::disk(self::DISK);
        $directory = self::compositionDir($runDir, $attempt);

        if ($disk->exists(self::attemptDir($runDir, $attempt))) {
            $disk->deleteDirectory(self::attemptDir($runDir, $attempt));
        }

        try {
            $page = SceneCompositionWriter::withDuration($html, $scene->durationSeconds, GeneratedPage::TEMPLATE_KEY);
        } catch (ScenePlanException) {
            throw new PageRejected([new PageIssue('root_duration', sprintf(
                'The root element must carry data-duration="<seconds>" (lowercase, double quotes, a plain positive number) next to data-composition-id="%s".',
                GeneratedPage::COMPOSITION_ID,
            ))]);
        }

        self::put($disk, "{$directory}/index.html", $page);
        self::put($disk, "{$directory}/".GeneratedPage::GUARD_FILE, self::read($this->guardSource()));

        foreach ($this->templates->files(GeneratedPage::TEMPLATE_KEY) as $target => $source) {
            if (str_starts_with($target, HyperFramesTemplates::SHARED.'/')) {
                self::put($disk, "{$directory}/{$target}", self::read($source));
            }
        }

        foreach ($scene->media as $target => $file) {
            try {
                $contents = Storage::disk($file['disk'])->get($file['path']);
            } catch (Throwable) {
                $contents = null;
            }

            if (! is_string($contents)) {
                throw new AnimationPilotException("Não foi possível ler o arquivo {$target} da cena.");
            }

            self::put($disk, "{$directory}/{$target}", $contents);
        }

        return $directory;
    }

    /**
     * @throws AnimationPilotException
     */
    private static function read(string $path): string
    {
        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new AnimationPilotException("Não foi possível ler {$path}.");
        }

        return $contents;
    }

    /**
     * @throws AnimationPilotException
     */
    private static function put(Filesystem $disk, string $path, string $contents): void
    {
        if (! $disk->put($path, $contents)) {
            throw new AnimationPilotException("Não foi possível gravar {$path}.");
        }
    }
}
