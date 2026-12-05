<?php

declare(strict_types=1);

namespace App\Domain\Seo;

use App\Domain\Audio\SceneAudioAssets;
use App\Domain\Audio\ScriptScenes;
use App\Enums\AssetType;
use App\Models\ScriptRevision;
use App\Models\Video;

/**
 * SEO of a video without any paid call (decision 69): the script's `seo` as written, with the YouTube chapters
 * appended to the description.
 *
 * Chapter starts come from the real audio: each scene starts after the previous scenes' audio (`duration_ms` of the
 * video's newest scene `audio` asset) plus the pauses of {@see ScriptScenes::pauseBeforeMs()}, the same rule as the
 * narration file and the captions (decision 55). Chapter titles are the scenes' `section`.
 *
 * A payload without `seo` gives the script's `title`, an empty description (only the chapters) and no tags.
 */
final readonly class SeoBuilder
{
    /** Line of a chapter as written in a description: `m:ss Title` or `h:mm:ss Title`. */
    private const string CHAPTER_LINE = '/^(?:\d+:)?\d{1,2}:\d{2}[ \t]+\S/u';

    public function __construct(private SceneAudioAssets $audio) {}

    /**
     * @param  list<Chapter>|null  $chapters  the video's chapters when already computed ({@see chapters()})
     * @return array{title: string, description: string, tags: list<string>}
     *
     * @throws SeoUnavailable when a scene has no audio yet
     */
    public function forVideo(Video $video, ?array $chapters = null): array
    {
        $payload = $this->payload($video);
        $seo = is_array($payload['seo'] ?? null) ? $payload['seo'] : [];
        $title = is_string($seo['title'] ?? null) ? $seo['title'] : (is_string($payload['title'] ?? null) ? $payload['title'] : '');
        $description = is_string($seo['description'] ?? null) ? $seo['description'] : '';
        $tags = is_array($seo['tags'] ?? null) ? array_values(array_filter($seo['tags'], is_string(...))) : [];

        return [
            'title' => $title,
            'description' => self::appendChapters($description, $chapters ?? $this->chapters($video)),
            'tags' => $tags,
        ];
    }

    /**
     * Chapters of the video from its scene audio (empty when YouTube's rules leave fewer than 3).
     *
     * @return list<Chapter>
     *
     * @throws SeoUnavailable when a scene has no audio yet
     */
    public function chapters(Video $video): array
    {
        $revision = ScriptRevision::query()->findOrFail($video->script_revision_id);
        $scenes = ScriptScenes::fromRevision($revision);

        if ($scenes->count() === 0) {
            throw SeoUnavailable::noScenes();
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
        $block = ChapterBuilder::block($chapters);

        return match (true) {
            $block === '' => $description,
            trim($description) === '' => $block,
            default => $description."\n\n".$block,
        };
    }

    /**
     * Replaces the chapters block inside an existing description (an owner-edited one): the last run of chapter
     * lines starting with `0:00` gives way to the new block, in the same place; without such a run, the block is
     * appended as {@see appendChapters()} does. Without chapters, the old block is removed. The rest of the text is
     * kept (line breaks normalised to `\n`).
     *
     * @param  list<Chapter>  $chapters
     */
    public static function replaceChapters(string $description, array $chapters): string
    {
        $lines = preg_split('/\R/u', $description);
        $lines = $lines === false ? [$description] : $lines;
        [$start, $end] = self::lastChapterRun($lines);

        if ($start === null) {
            return self::appendChapters($description, $chapters);
        }

        $before = rtrim(implode("\n", array_slice($lines, 0, $start)));
        $after = ltrim(implode("\n", array_slice($lines, $end)), "\n");
        $block = ChapterBuilder::block($chapters);

        return implode("\n\n", array_values(array_filter([$before, $block, $after], static fn (string $part): bool => $part !== '')));
    }

    /**
     * Start (inclusive) and end (exclusive) of the last run of chapter lines whose first line is at 0:00.
     *
     * @param  list<string>  $lines
     * @return array{0: int|null, 1: int}
     */
    private static function lastChapterRun(array $lines): array
    {
        $found = [null, 0];
        $count = count($lines);

        for ($index = 0; $index < $count; $index++) {
            if (! str_starts_with($lines[$index], '0:00') || preg_match(self::CHAPTER_LINE, $lines[$index]) !== 1) {
                continue;
            }

            $end = $index + 1;
            while ($end < $count && preg_match(self::CHAPTER_LINE, $lines[$end]) === 1) {
                $end++;
            }

            $found = [$index, $end];
            $index = $end - 1;
        }

        return $found;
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
