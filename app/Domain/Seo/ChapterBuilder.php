<?php

declare(strict_types=1);

namespace App\Domain\Seo;

/**
 * YouTube chapters of a video from the start of its scenes (decision 69), following YouTube's rules: the first
 * chapter at 0:00, at least 3 chapters, each at least 10 s long.
 *
 * Input: one entry per scene in narration order, `title` = the scene's `section` and `start_ms` = when the scene
 * starts in the narration. Then:
 * 1. titles are trimmed with whitespace collapsed; a scene with an empty title belongs to the chapter before it
 *    (leading ones to the first chapter);
 * 2. consecutive scenes with the same title are one chapter, starting at the first of them;
 * 3. the first chapter starts at 0:00;
 * 4. a chapter shorter than 10 s is merged into the previous one (the first chapter, having none, into the next
 *    one, which then starts at 0:00); after each merge, neighbours with the same title are joined again. The last
 *    chapter ends at `$durationMs` (when not given, it counts as long enough);
 * 5. fewer than 3 chapters left → no chapters at all.
 */
final class ChapterBuilder
{
    public const int MIN_CHAPTERS = 3;

    public const int MIN_CHAPTER_MS = 10_000;

    /**
     * @param  list<array{title: string, start_ms: int}>  $sceneStarts
     * @param  int|null  $durationMs  length of the whole video (end of the last chapter)
     * @return list<Chapter>
     */
    public static function build(array $sceneStarts, ?int $durationMs = null): array
    {
        /** @var list<array{title: string, start_ms: int}> $chapters */
        $chapters = [];

        foreach ($sceneStarts as $scene) {
            $title = trim((string) preg_replace('/\s+/u', ' ', $scene['title']));

            if ($title === '') {
                continue;
            }

            $chapters[] = ['title' => $title, 'start_ms' => max(0, $scene['start_ms'])];
        }

        $chapters = self::joinSameTitles($chapters);

        if ($chapters === []) {
            return [];
        }

        $chapters[0]['start_ms'] = 0;

        while (count($chapters) > 1 && ($short = self::firstShort($chapters, $durationMs)) !== null) {
            if ($short === 0) {
                array_shift($chapters);
                $chapters[0]['start_ms'] = 0;
            } else {
                array_splice($chapters, $short, 1);
            }

            $chapters = self::joinSameTitles($chapters);
        }

        if (count($chapters) < self::MIN_CHAPTERS) {
            return [];
        }

        return array_map(static fn (array $chapter): Chapter => new Chapter($chapter['title'], $chapter['start_ms']), $chapters);
    }

    /**
     * The chapters block of the description: one `m:ss Title` line per chapter (empty without chapters).
     *
     * @param  list<Chapter>  $chapters
     */
    public static function block(array $chapters): string
    {
        return implode("\n", array_map(static fn (Chapter $chapter): string => $chapter->line(), $chapters));
    }

    /**
     * @param  list<array{title: string, start_ms: int}>  $chapters
     * @return list<array{title: string, start_ms: int}>
     */
    private static function joinSameTitles(array $chapters): array
    {
        $joined = [];

        foreach ($chapters as $chapter) {
            $last = $joined === [] ? null : $joined[array_key_last($joined)];

            if ($last !== null && $last['title'] === $chapter['title']) {
                continue;
            }

            $joined[] = $chapter;
        }

        return $joined;
    }

    /**
     * Index of the first chapter shorter than {@see self::MIN_CHAPTER_MS}, or null.
     *
     * @param  list<array{title: string, start_ms: int}>  $chapters
     */
    private static function firstShort(array $chapters, ?int $durationMs): ?int
    {
        foreach ($chapters as $index => $chapter) {
            $end = $chapters[$index + 1]['start_ms'] ?? $durationMs;

            if ($end !== null && $end - $chapter['start_ms'] < self::MIN_CHAPTER_MS) {
                return $index;
            }
        }

        return null;
    }
}
