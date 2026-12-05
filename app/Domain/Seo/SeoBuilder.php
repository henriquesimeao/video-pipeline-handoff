<?php

declare(strict_types=1);

namespace App\Domain\Seo;

use App\Domain\Audio\SceneAudioAssets;
use App\Domain\Audio\ScriptScenes;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Models\PipelineStep;
use App\Models\ScriptRevision;
use App\Models\Video;

/**
 * SEO of a video without any paid call (decision 69): the script's `seo` as written, with the YouTube chapters
 * appended to the description — unless the description already has its own chapter list
 * ({@see SeoDescription::hasChapterList()}), so the video never gets two lists.
 *
 * Chapter starts come from the real audio: each scene starts after the previous scenes' audio (`duration_ms` of the
 * video's newest scene `audio` asset) plus the pauses of {@see ScriptScenes::pauseBeforeMs()}, the same rule as the
 * narration file and the captions (decision 55). Chapter titles are the scenes' `section`. Nothing is built while
 * any `audio` step of the video is not `done` (a scene being redone still has its old asset).
 *
 * A payload without `seo` gives the script's `title`, an empty description (only the chapters) and no tags.
 */
final readonly class SeoBuilder
{
    public function __construct(private SceneAudioAssets $audio) {}

    /**
     * @param  list<Chapter>|null  $chapters  the video's chapters when already computed ({@see chapters()})
     * @return array{title: string, description: string, tags: list<string>}
     *
     * @throws SeoUnavailable when the audio is not complete yet
     */
    public function forVideo(Video $video, ?array $chapters = null): array
    {
        $seo = $this->payloadSeo($video);
        $block = ChapterBuilder::block($chapters ?? $this->chapters($video));

        if (! SeoDescription::hasChapterList($seo['description'])) {
            $seo['description'] = SeoDescription::append($seo['description'], $block);
        }

        return $seo;
    }

    /**
     * The script's SEO exactly as written (title falling back to the script title).
     *
     * @return array{title: string, description: string, tags: list<string>}
     */
    public function payloadSeo(Video $video): array
    {
        $payload = $this->payload($video);
        $seo = is_array($payload['seo'] ?? null) ? $payload['seo'] : [];
        $title = is_string($seo['title'] ?? null) ? $seo['title'] : (is_string($payload['title'] ?? null) ? $payload['title'] : '');

        return [
            'title' => $title,
            'description' => is_string($seo['description'] ?? null) ? $seo['description'] : '',
            'tags' => is_array($seo['tags'] ?? null) ? array_values(array_filter($seo['tags'], is_string(...))) : [],
        ];
    }

    /**
     * Chapters of the video from its scene audio (empty when YouTube's rules leave fewer than 3).
     *
     * @return list<Chapter>
     *
     * @throws SeoUnavailable when the audio is not complete yet, or the revision has no scenes
     */
    public function chapters(Video $video): array
    {
        $revision = ScriptRevision::query()->findOrFail($video->script_revision_id);
        $scenes = ScriptScenes::fromRevision($revision);

        if ($scenes->count() === 0) {
            throw SeoUnavailable::noScenes();
        }

        $pending = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Audio)
            ->where('status', '!=', PipelineStepStatus::Done)
            ->count();

        if ($pending > 0) {
            throw SeoUnavailable::audioInProgress($pending);
        }

        $style = $video->resolveChannel()->audioStyle();
        $starts = [];
        $position = 0;

        foreach ($scenes->scenes as $scene) {
            $audio = $this->audio->latest($video, $scene->sceneId, AssetType::Audio);
            $durationMs = $audio === null ? null : (SceneAudioAssets::meta($audio)['duration_ms'] ?? null);

            if (! is_int($durationMs) || $durationMs < 0) {
                throw SeoUnavailable::missingAudio($scene->sceneId);
            }

            $position += $scenes->pauseBeforeMs($scene, $style);
            $starts[] = ['title' => $scene->section ?? '', 'start_ms' => $position];
            $position += $durationMs;
        }

        return ChapterBuilder::build($starts, $position);
    }

    /**
     * `$description` + a blank line + the chapters block (unchanged when there are no chapters).
     *
     * @param  list<Chapter>  $chapters
     */
    public static function appendChapters(string $description, array $chapters): string
    {
        return SeoDescription::append($description, ChapterBuilder::block($chapters));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function payload(Video $video): array
    {
        $payload = ScriptRevision::query()->whereKey($video->script_revision_id)->value('payload');

        return is_array($payload) ? $payload : [];
    }
}
