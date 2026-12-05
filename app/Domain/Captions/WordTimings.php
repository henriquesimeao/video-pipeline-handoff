<?php

declare(strict_types=1);

namespace App\Domain\Captions;

/**
 * Words of a scene with scene-relative times.
 *
 * A word is a maximal run of non-whitespace characters of the narration; punctuation stays attached (`elevator,`)
 * and brackets that belong to the narration are kept (`in [1854]`). Its start is the start of its first character
 * and its end the end of its last one.
 *
 * Character times come from {@see SceneAlignmentFile::timingSource()}:
 * - exact, when the timed characters are `text_sent`: the first `tag_prefix_length` characters (the audio tag
 *   prefix, decision 52) are skipped and the rest maps one to one to the narration; also exact when the timed
 *   characters are the narration itself;
 * - approximate (`estimated`), when they differ (e.g. `normalized_alignment` spells numbers out): each narration
 *   character takes the time of the timed character at the same relative position;
 * - estimated, when the file has no timings: the words are spread over `duration_ms` in proportion to their length.
 *
 * Times are clamped so that, within a scene, every word ends at or after its start, starts at or after the previous
 * word's end, and stays inside `duration_ms` (when it is greater than 0).
 */
final class WordTimings
{
    private const string WHITESPACE = '/^[\s\p{Z}]$/u';

    /**
     * @return list<Word>
     */
    public static function fromScene(SceneAlignmentFile $scene): array
    {
        $characters = mb_str_split($scene->narration);
        $spans = self::wordSpans($characters);

        if ($spans === []) {
            return [];
        }

        $source = $scene->timingSource();
        $mapping = $source === null ? null : self::characterMapping($scene, $source, count($characters));

        if ($source === null || $mapping === null) {
            return self::distribute($scene, $spans);
        }

        [$offset, $exact] = $mapping;
        $available = $source->count() - $offset;
        $words = [];
        $previousEnd = 0;

        foreach ($spans as [$first, $last, $text]) {
            $startIndex = $exact ? $offset + $first : $offset + intdiv($first * $available, count($characters));
            $endIndex = $exact ? $offset + $last : $offset + intdiv($last * $available, count($characters));

            [$start, $end] = self::clamp($source->startsMs[$startIndex], $source->endsMs[$endIndex], $previousEnd, $scene->durationMs);
            $words[] = new Word($scene->sceneId, $text, $start, $end, ! $exact);
            $previousEnd = $end;
        }

        return $words;
    }

    /**
     * Start index, end index (inclusive) and text of every word.
     *
     * @param  list<string>  $characters
     * @return list<array{int, int, string}>
     */
    private static function wordSpans(array $characters): array
    {
        $spans = [];
        $start = null;

        foreach ($characters as $index => $character) {
            $isSpace = preg_match(self::WHITESPACE, $character) === 1;

            if (! $isSpace && $start === null) {
                $start = $index;
            }

            if ($isSpace && $start !== null) {
                $spans[] = [$start, $index - 1, implode('', array_slice($characters, $start, $index - $start))];
                $start = null;
            }
        }

        if ($start !== null) {
            $spans[] = [$start, count($characters) - 1, implode('', array_slice($characters, $start))];
        }

        return $spans;
    }

    /**
     * Index of the timed character of the narration's first character, and whether the mapping is one to one.
     * Null when there is no timed character to map to.
     *
     * @return array{int, bool}|null
     */
    private static function characterMapping(SceneAlignmentFile $scene, CharacterAlignment $source, int $narrationLength): ?array
    {
        $timed = $source->text();
        $oneCharacterEach = mb_strlen($timed) === $source->count();
        $prefix = mb_substr($scene->textSent, 0, $scene->tagPrefixLength);

        if ($oneCharacterEach && $timed === $scene->textSent
            && mb_substr($scene->textSent, $scene->tagPrefixLength) === $scene->narration) {
            return [$scene->tagPrefixLength, true];
        }

        if ($oneCharacterEach && $timed === $scene->narration) {
            return [0, true];
        }

        $offset = $prefix !== '' && $oneCharacterEach && str_starts_with($timed, $prefix) ? $scene->tagPrefixLength : 0;

        return $source->count() - $offset > 0 && $narrationLength > 0 ? [$offset, false] : null;
    }

    /**
     * Spreads the words over the scene duration in proportion to their length (no timings in the file).
     *
     * @param  list<array{int, int, string}>  $spans
     * @return list<Word>
     */
    private static function distribute(SceneAlignmentFile $scene, array $spans): array
    {
        $total = array_sum(array_map(static fn (array $span): int => mb_strlen($span[2]), $spans));
        $before = 0;
        $words = [];

        foreach ($spans as [, , $text]) {
            $after = $before + mb_strlen($text);
            $words[] = new Word(
                $scene->sceneId,
                $text,
                intdiv($scene->durationMs * $before, $total),
                intdiv($scene->durationMs * $after, $total),
                true,
            );
            $before = $after;
        }

        return $words;
    }

    /**
     * @return array{int, int}
     */
    private static function clamp(int $start, int $end, int $previousEnd, int $durationMs): array
    {
        $start = max($start, $previousEnd);
        $end = max($end, $start);

        if ($durationMs > 0) {
            $start = min($start, $durationMs);
            $end = min($end, $durationMs);
        }

        return [$start, $end];
    }
}
