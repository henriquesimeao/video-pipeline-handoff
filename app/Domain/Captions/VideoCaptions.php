<?php

declare(strict_types=1);

namespace App\Domain\Captions;

use App\Enums\AssetType;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Builds a video's captions from its scene alignment files (T09 §1) and stores them on disk `local`
 * (decision 54), in a folder of their own per run, `videos/<video_id>/captions/<ulid>/`:
 * - `captions.srt` and `captions.vtt` (sent to YouTube);
 * - `words.json` (word timings for burned-in captions).
 *
 * Scenes follow the order of the revision payload; each one uses its newest `alignment` asset of this video, and the
 * section of the payload for the pause rule. The video's previous `caption` assets are replaced by three new ones
 * (`meta`: `format` srt|vtt|words, `language` = channel language, `cues` or `words` count, `estimated` = whether
 * any scene's times were not exact). Running it twice on the same files gives files with the same contents.
 *
 * Replacement is safe: the three files are written and checked (write result and size) first; any failure removes
 * this run's folder and leaves the previous assets and files untouched. Then one transaction creates the new assets
 * and deletes the old rows. Only after the commit are the replaced files deleted, and the older run folders that no
 * asset references. Folders of newer runs (greater ULID) are never touched.
 */
final class VideoCaptions
{
    public const string DISK = 'local';

    /**
     * @param  (Closure(): void)|null  $insideTransaction  runs first in the swap transaction (e.g. the job checks its
     *                                                     run token and marks the step done); throwing aborts the swap
     * @return list<Asset> the new caption assets (srt, vtt, words)
     *
     * @throws CaptionsFailed when a scene has no usable alignment file or a file cannot be written
     * @throws StaleCaptionsRun when `$insideTransaction` finds that a newer run took over (nothing is swapped)
     */
    public function build(Video $video, ?PipelineStep $step = null, ?Closure $insideTransaction = null): array
    {
        $channel = $video->resolveChannel();
        $style = $channel->audioStyle();
        $scenes = $this->loadScenes($video);

        $words = CaptionTimeline::build($scenes, $style);
        $cues = CueBuilder::build($words, CaptionTimeline::totalDurationMs($scenes, $style));
        $estimated = array_any($words, static fn (Word $word): bool => $word->estimated)
            || array_any($scenes, static fn (SceneAlignmentFile $scene): bool => $scene->isEstimated());
        $language = (string) $channel->language;
        $runId = (string) Str::ulid();
        $directory = self::directory($video)."/{$runId}";

        $files = [
            ['format' => 'srt', 'path' => "{$directory}/captions.srt", 'contents' => SrtWriter::write($cues), 'count' => ['cues' => count($cues)]],
            ['format' => 'vtt', 'path' => "{$directory}/captions.vtt", 'contents' => VttWriter::write($cues), 'count' => ['cues' => count($cues)]],
            ['format' => 'words', 'path' => "{$directory}/words.json", 'contents' => WordsJsonWriter::write($words, $language), 'count' => ['words' => count($words)]],
        ];

        $disk = Storage::disk(self::DISK);

        try {
            foreach ($files as $file) {
                $this->write($disk, $file['path'], $file['contents']);
            }

            [$assets, $replaced] = DB::transaction(function () use ($video, $step, $files, $language, $estimated, $insideTransaction): array {
                if ($insideTransaction !== null) {
                    $insideTransaction();
                }

                $previous = $video->assets()->where('type', AssetType::Caption)->lockForUpdate()->get();

                $created = array_map(static fn (array $file): Asset => $video->assets()->create([
                    'pipeline_step_id' => $step?->getKey(),
                    'type' => AssetType::Caption,
                    'scene_key' => null,
                    'disk' => self::DISK,
                    'path' => $file['path'],
                    'meta' => ['format' => $file['format'], 'language' => $language, ...$file['count'], 'estimated' => $estimated],
                    'checksum' => hash('sha256', $file['contents']),
                    'input_hash' => null,
                ]), $files);

                foreach ($previous as $asset) {
                    $asset->delete();
                }

                return [$created, $previous->all()];
            });
        } catch (Throwable $exception) {
            $disk->deleteDirectory($directory);

            throw $exception;
        }

        try {
            $this->deleteUnreferencedFiles($replaced);
            $this->deleteOlderRuns($video, $runId);
        } catch (Throwable $exception) {
            // The new captions are committed; a leftover file only wastes space and is removed by the next run.
            report($exception);
        }

        return $assets;
    }

    /**
     * Folder that holds the run folders of a video's captions.
     */
    public static function directory(Video $video): string
    {
        return "videos/{$video->getKey()}/captions";
    }

    /**
     * Writes a file and checks it landed whole. The `local` disk reports failures by returning false instead of
     * throwing, so the result and the stored size are both checked.
     *
     * @throws CaptionsFailed
     */
    private function write(Filesystem $disk, string $path, string $contents): void
    {
        try {
            $written = $disk->put($path, $contents) === true && $disk->size($path) === strlen($contents);
        } catch (Throwable $exception) {
            throw CaptionsFailed::writeFailed(basename($path), $exception);
        }

        if (! $written) {
            throw CaptionsFailed::writeFailed(basename($path));
        }
    }

    /**
     * Alignment files of the revision's scenes, in payload order.
     *
     * @return list<SceneAlignmentFile>
     *
     * @throws CaptionsFailed
     */
    private function loadScenes(Video $video): array
    {
        $payloadScenes = $this->payloadScenes($video);

        if ($payloadScenes === []) {
            throw CaptionsFailed::noScenes();
        }

        $newest = [];

        $alignments = $video->assets()
            ->where('type', AssetType::Alignment)
            ->whereNotNull('scene_key')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        foreach ($alignments as $asset) {
            $newest[(string) $asset->scene_key] ??= $asset;
        }

        $scenes = [];

        foreach ($payloadScenes as ['scene_id' => $sceneId, 'section' => $section]) {
            $asset = $newest[$sceneId] ?? throw CaptionsFailed::missingAlignment($sceneId);
            $disk = Storage::disk((string) $asset->disk);
            $path = (string) $asset->path;

            if (! $disk->exists($path)) {
                throw CaptionsFailed::missingFile($sceneId);
            }

            try {
                $scene = SceneAlignmentFile::fromJson((string) $disk->get($path));
            } catch (InvalidSceneAlignment $exception) {
                throw CaptionsFailed::invalidFile($sceneId, $exception);
            }

            if ($scene->sceneId !== $sceneId) {
                throw CaptionsFailed::sceneMismatch($sceneId, $scene->sceneId);
            }

            $scenes[] = $scene->withSection($section);
        }

        return $scenes;
    }

    /**
     * `scene_id` and `section` of every scene of the revision payload, in order.
     *
     * @return list<array{scene_id: string, section: string}>
     */
    private function payloadScenes(Video $video): array
    {
        // Eloquent's value() applies the `array` cast of the payload.
        $payload = $video->scriptRevision()->value('payload');
        $scenes = is_array($payload) && is_array($payload['scenes'] ?? null) ? $payload['scenes'] : [];
        $result = [];

        foreach ($scenes as $scene) {
            if (is_array($scene) && is_string($scene['scene_id'] ?? null)) {
                $result[] = [
                    'scene_id' => $scene['scene_id'],
                    'section' => is_string($scene['section'] ?? null) ? $scene['section'] : '',
                ];
            }
        }

        return $result;
    }

    /**
     * Deletes the files of replaced caption assets that no other asset points to.
     *
     * @param  list<Asset>  $replaced
     */
    private function deleteUnreferencedFiles(array $replaced): void
    {
        foreach ($replaced as $asset) {
            $disk = (string) $asset->disk;
            $path = (string) $asset->path;

            if (! Asset::query()->where('disk', $disk)->where('path', $path)->exists()) {
                Storage::disk($disk)->delete($path);
            }
        }
    }

    /**
     * Deletes the run folders older than `$currentRunId` that no asset references (replaced runs and runs that
     * failed or crashed before the swap). Newer folders belong to a run that may still be writing.
     */
    private function deleteOlderRuns(Video $video, string $currentRunId): void
    {
        $disk = Storage::disk(self::DISK);

        foreach ($disk->directories(self::directory($video)) as $directory) {
            $runId = basename($directory);

            if (! Str::isUlid($runId) || strcmp($runId, $currentRunId) >= 0) {
                continue;
            }

            $referenced = Asset::query()
                ->where('disk', self::DISK)
                ->where('path', 'like', $directory.'/%')
                ->exists();

            if (! $referenced) {
                $disk->deleteDirectory($directory);
            }
        }
    }
}
