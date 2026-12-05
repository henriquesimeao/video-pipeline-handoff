<?php

declare(strict_types=1);

namespace App\Domain\Captions;

/**
 * Groups timed words into caption cues.
 *
 * A new cue starts when the next word:
 * - belongs to another scene (a cue never crosses scenes);
 * - comes after a silence of at least {@see self::SILENCE_BREAK_MS};
 * - would make the cue longer than {@see self::MAX_DURATION_MS} (first word start to last word end);
 * - would not fit in {@see self::MAX_LINES} lines of {@see self::MAX_LINE_CHARS} characters.
 * A cue also ends after a word ending a sentence (`.`, `!`, `?`, `…`) and, once the cue text is over
 * {@see self::SOFT_BREAK_CHARS} characters, after a word ending a clause (`,`, `;`, `:`); closing quotes and
 * brackets after the mark are allowed (`“Why?”`). Lengths count graphemes (`👋🏽` and `é` written as `e` + accent are
 * one character each).
 *
 * A cue longer than one line is split on the space that leaves both lines closest in length. A single word that is
 * too long or too slow becomes a cue on its own (words are never cut).
 *
 * A cue shorter than {@see self::MIN_DURATION_MS} is extended into the gap that follows it, never past the start of
 * the next cue (nor past `$timelineEndMs` for the last one, when given). A cue that still has no duration (its words
 * have no time and the next cue, or the end of the timeline, starts right there) is dropped and its words are merged
 * into the previous cue (into the next one when it is the first); a lone cue with no duration and nothing to merge
 * into lasts {@see self::MIN_DURATION_MS}.
 */
final class CueBuilder
{
    public const int MAX_LINE_CHARS = 42;

    public const int MAX_LINES = 2;

    public const int MAX_DURATION_MS = 7_000;

    public const int MIN_DURATION_MS = 800;

    public const int SOFT_BREAK_CHARS = 32;

    public const int SILENCE_BREAK_MS = 500;

    private const string SENTENCE_END = '/[.!?…][\'"”’»)\]]*$/u';

    private const string CLAUSE_END = '/[,;:][\'"”’»)\]]*$/u';

    /**
     * @param  list<Word>  $words  absolute times, in order ({@see CaptionTimeline::build()})
     * @return list<Cue>
     */
    public static function build(array $words, ?int $timelineEndMs = null): array
    {
        $groups = self::group($words);
        $entries = [];

        foreach ($groups as $index => $group) {
            $start = $group[0]->startMs;
            $end = $group[array_key_last($group)]->endMs;

            if ($end - $start < self::MIN_DURATION_MS) {
                $limit = isset($groups[$index + 1]) ? $groups[$index + 1][0]->startMs : ($timelineEndMs ?? PHP_INT_MAX);
                $end = max($end, min($start + self::MIN_DURATION_MS, $limit));
            }

            $entries[] = ['words' => $group, 'start' => $start, 'end' => $end];
        }

        return array_map(static fn (array $entry): Cue => new Cue(
            $entry['words'][0]->sceneId,
            $entry['start'],
            $entry['end'],
            self::layout($entry['words']) ?? [self::text($entry['words'])],
        ), self::mergeEmptyCues($entries));
    }

    /**
     * Lines of the words: one line when it fits, else the most balanced split in two lines; null when the words do
     * not fit. A single word always fits.
     *
     * @param  non-empty-list<Word>  $words
     * @return list<string>|null
     */
    public static function layout(array $words): ?array
    {
        $text = self::text($words);

        if (count($words) === 1 || self::length($text) <= self::MAX_LINE_CHARS) {
            return [$text];
        }

        $best = null;
        $bestDifference = PHP_INT_MAX;

        for ($split = 1; $split < count($words); $split++) {
            $first = self::text(array_slice($words, 0, $split));
            $second = self::text(array_slice($words, $split));
            $firstLength = self::length($first);
            $secondLength = self::length($second);

            if ($firstLength <= self::MAX_LINE_CHARS && $secondLength <= self::MAX_LINE_CHARS
                && abs($firstLength - $secondLength) < $bestDifference) {
                $best = [$first, $second];
                $bestDifference = abs($firstLength - $secondLength);
            }
        }

        return $best;
    }

    /**
     * Visible length of a text, in graphemes.
     */
    public static function length(string $text): int
    {
        $length = grapheme_strlen($text);

        return is_int($length) ? $length : mb_strlen($text);
    }

    /**
     * @param  list<Word>  $words
     * @return list<non-empty-list<Word>>
     */
    private static function group(array $words): array
    {
        $groups = [];
        $current = [];

        foreach ($words as $word) {
            if ($current !== [] && self::startsNewCue($current, $word)) {
                $groups[] = $current;
                $current = [];
            }

            $current[] = $word;

            if (self::endsCue($current, $word)) {
                $groups[] = $current;
                $current = [];
            }
        }

        if ($current !== []) {
            $groups[] = $current;
        }

        return $groups;
    }

    /**
     * Drops cues with no duration, merging their words into the previous cue (or the next one when there is no
     * previous cue).
     *
     * @param  list<array{words: non-empty-list<Word>, start: int, end: int}>  $entries
     * @return list<array{words: non-empty-list<Word>, start: int, end: int}>
     */
    private static function mergeEmptyCues(array $entries): array
    {
        $result = [];
        $carried = null;

        foreach ($entries as $entry) {
            if ($carried !== null) {
                $entry = ['words' => [...$carried['words'], ...$entry['words']], 'start' => $carried['start'], 'end' => $entry['end']];
                $carried = null;
            }

            if ($entry['end'] > $entry['start']) {
                $result[] = $entry;

                continue;
            }

            if ($result === []) {
                $carried = $entry;

                continue;
            }

            $previous = array_pop($result);
            $result[] = [
                'words' => [...$previous['words'], ...$entry['words']],
                'start' => $previous['start'],
                'end' => max($previous['end'], $entry['end']),
            ];
        }

        if ($carried !== null) {
            $result[] = [...$carried, 'end' => $carried['start'] + self::MIN_DURATION_MS];
        }

        return $result;
    }

    /**
     * @param  non-empty-list<Word>  $current
     */
    private static function startsNewCue(array $current, Word $next): bool
    {
        $last = $current[array_key_last($current)];

        return $next->sceneId !== $last->sceneId
            || $next->startMs - $last->endMs >= self::SILENCE_BREAK_MS
            || $next->endMs - $current[0]->startMs > self::MAX_DURATION_MS
            || self::layout([...$current, $next]) === null;
    }

    /**
     * @param  non-empty-list<Word>  $current
     */
    private static function endsCue(array $current, Word $last): bool
    {
        if (preg_match(self::SENTENCE_END, $last->text) === 1) {
            return true;
        }

        return preg_match(self::CLAUSE_END, $last->text) === 1 && self::length(self::text($current)) > self::SOFT_BREAK_CHARS;
    }

    /**
     * @param  list<Word>  $words
     */
    private static function text(array $words): string
    {
        return implode(' ', array_map(static fn (Word $word): string => $word->text, $words));
    }
}
