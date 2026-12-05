<?php

declare(strict_types=1);

namespace App\Domain\Captions;

use App\Enums\AssetType;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Builds a video's captions from its scene alignment files (T09 §1) and stores them on disk `local`
 * (decision 54):
 * - `videos/<video_id>/captions/captions.srt` and `captions.vtt` (sent to YouTube);
 * - `videos/<video_id>/captions/words.json` (word timings for burned-in captions).
 *
 * Scenes follow the order of the revision payload; each one uses its newest `alignment` asset of this video, and the
 * section of the payload for the pause rule. The video's previous `caption` assets are replaced by three new ones
 * (`meta`: `format` srt|vtt|words, `language` = channel language, `cues` or `words` count, `estimated` = whether
 * any scene's times were not exact). Running it twice on the same files gives the same files.
 */
final class VideoCaptions
{
    public const string DISK = 'local';

    /**
     * @return list<Asset> the new caption assets (srt, vtt, words)
     *
     * @throws CaptionsFailed when a scene has no usable alignment file
     */
    public function build(Video $video, ?PipelineStep $step = null): array
    {
        $channel = $video->resolveChannel();
        $style = $channel->audioStyle();
        $scenes = $this->loadScenes($video);

        $words = CaptionTimeline::build($scenes, $style);
        $cues = CueBuilder::build($words, CaptionTimeline::totalDurationMs($scenes, $style));
        $estimated = array_any($words, static fn (Word $word): bool => $word->estimated)
            || array_any($scenes, static fn (SceneAlignmentFile $scene): bool => $scene->isEstimated());
        $language = (string) $channel->language;
        $directory = "videos/{$video->getKey()}/captions";

        $files = [
            ['format' => 'srt', 'path' => "{$directory}/captions.srt", 'contents' => SrtWriter::write($cues), 'count' => ['cues' => count($cues)]],
            ['format' => 'vtt', 'path' => "{$directory}/captions.vtt", 'contents' => VttWriter::write($cues), 'count' => ['cues' => count($cues)]],
            ['format' => 'words', 'path' => "{$directory}/words.json", 'contents' => WordsJsonWriter::write($words, $language), 'count' => ['words' => count($words)]],
        ];

        $disk = Storage::disk(self::DISK);

        foreach ($files as $file) {
            $disk->put($file['path'], $file['contents']);
        }

        $previous = $video->assets()->where('type', AssetType::Caption)->get();

        $assets = DB::transaction(function () use ($video, $step, $files, $previous, $language, $estimated): array {
            foreach ($previous as $asset) {
                $asset->delete();
            }

            return array_map(static fn (array $file): Asset => $video->assets()->create([
                'pipeline_step_id' => $step?->getKey(),
                'type' => AssetType::Caption,
                'scene_key' => null,
                'disk' => self::DISK,
                'path' => $file['path'],
                'meta' => ['format' => $file['format'], 'language' => $language, ...$file['count'], 'estimated' => $estimated],
                'checksum' => hash('sha256', $file['contents']),
                'input_hash' => null,
            ]), $files);
        });

        $this->deleteUnreferencedFiles($previous->all(), array_column($files, 'path'));

        return $assets;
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
     * Deletes the files of replaced caption assets, unless a new caption was written at the same path or another
     * asset still points to the file.
     *
     * @param  list<Asset>  $replaced
     * @param  list<string>  $writtenPaths
     */
    private function deleteUnreferencedFiles(array $replaced, array $writtenPaths): void
    {
        foreach ($replaced as $asset) {
            $disk = (string) $asset->disk;
            $path = (string) $asset->path;

            if ($disk === self::DISK && in_array($path, $writtenPaths, true)) {
                continue;
            }

            $stillUsed = Asset::query()->where('disk', $disk)->where('path', $path)->exists();

            if (! $stillUsed) {
                Storage::disk($disk)->delete($path);
            }
        }
    }
}
