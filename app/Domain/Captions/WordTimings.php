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
 * - exact, when the non-whitespace code points of the timed items equal the narration's, in order (whitespace
 *   differences are ignored: double spaces, newlines, non-breaking spaces). The timed items that spell the audio tag
 *   prefix (the first `tag_prefix_length` characters of `text_sent`, decision 52) are skipped first; a timed item
 *   with several code points (`👋🏽`) gives its times to all of them;
 * - approximate (`estimated`), when they differ (e.g. `normalized_alignment` spells numbers out): narration
 *   character i of n covers the timed items from ⌊i·m/n⌋ to ⌊(i+1)·m/n⌋ − 1 (at least one) of the m items after the
 *   prefix; a word starts at the first item of its first character and ends at the last item of its last character,
 *   so the last character of the narration ends with the last timed item;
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
        $source = $scene->timingSource();

        if ($spans === []) {
            return [];
        }

        if ($source === null) {
            return self::distribute($scene, $spans);
        }

        $prefixItems = self::prefixItemCount($scene, $source);
        $exact = null;

        foreach (array_unique([$prefixItems ?? 0, 0]) as $firstItem) {
            $exact ??= self::exactMapping($characters, $source, $firstItem);
        }

        if ($exact !== null) {
            return self::words($scene, $source, $spans, static fn (int $first, int $last): array => [$exact[$first], $exact[$last]], false);
        }

        $offset = $prefixItems ?? 0;
        $available = $source->count() - $offset;
        $length = count($characters);

        if ($available <= 0) {
            return self::distribute($scene, $spans);
        }

        return self::words($scene, $source, $spans, static fn (int $first, int $last): array => [
            $offset + intdiv($first * $available, $length),
            $offset + max(intdiv($last * $available, $length), intdiv(($last + 1) * $available, $length) - 1),
        ], true);
    }

    /**
     * @param  list<array{int, int, string}>  $spans
     * @param  callable(int, int): array{int, int}  $items  first and last timed item of a word, from its first and last narration character
     * @return list<Word>
     */
    private static function words(SceneAlignmentFile $scene, CharacterAlignment $source, array $spans, callable $items, bool $estimated): array
    {
        $words = [];
        $previousEnd = 0;

        foreach ($spans as [$first, $last, $text]) {
            [$startItem, $endItem] = $items($first, $last);
            [$start, $end] = self::clamp($source->startsMs[$startItem], $source->endsMs[$endItem], $previousEnd, $scene->durationMs);
            $words[] = new Word($scene->sceneId, $text, $start, $end, $estimated);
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
            $isSpace = self::isWhitespace($character);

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
     * Number of timed items that spell the tag prefix exactly (0 without prefix); null when the timed items do not
     * start with it (e.g. the timings cover the narration only).
     */
    private static function prefixItemCount(SceneAlignmentFile $scene, CharacterAlignment $source): ?int
    {
        if ($scene->tagPrefixLength === 0) {
            return 0;
        }

        $prefix = mb_substr($scene->textSent, 0, $scene->tagPrefixLength);
        $spelled = '';

        foreach ($source->characters as $index => $item) {
            $spelled .= $item;
            $length = mb_strlen($spelled);

            if ($length >= $scene->tagPrefixLength) {
                return $length === $scene->tagPrefixLength && $spelled === $prefix ? $index + 1 : null;
            }
        }

        return null;
    }

    /**
     * Timed item of every non-whitespace narration character, when the non-whitespace code points of the items
     * from `$firstItem` on equal the narration's; null otherwise.
     *
     * @param  list<string>  $characters  narration code points
     * @return array<int, int>|null
     */
    private static function exactMapping(array $characters, CharacterAlignment $source, int $firstItem): ?array
    {
        $timed = [];

        for ($item = $firstItem; $item < $source->count(); $item++) {
            foreach (mb_str_split($source->characters[$item]) as $codePoint) {
                if (! self::isWhitespace($codePoint)) {
                    $timed[] = [$codePoint, $item];
                }
            }
        }

        $mapping = [];
        $next = 0;

        foreach ($characters as $index => $character) {
            if (self::isWhitespace($character)) {
                continue;
            }

            if (! isset($timed[$next]) || $timed[$next][0] !== $character) {
                return null;
            }

            $mapping[$index] = $timed[$next][1];
            $next++;
        }

        return $next === count($timed) ? $mapping : null;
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

    private static function isWhitespace(string $character): bool
    {
        return preg_match(self::WHITESPACE, $character) === 1;
    }
}
