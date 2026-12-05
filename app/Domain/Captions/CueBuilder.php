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
 * brackets after the mark are allowed (`“Why?”`).
 *
 * A cue longer than one line is split on the space that leaves both lines closest in length. A single word that is
 * too long or too slow becomes a cue on its own (words are never cut).
 *
 * A cue shorter than {@see self::MIN_DURATION_MS} is extended into the gap that follows it, never past the start of
 * the next cue (nor past `$timelineEndMs` for the last one, when given).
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

        $cues = array_map(static fn (array $group): Cue => new Cue(
            $group[0]->sceneId,
            $group[0]->startMs,
            $group[array_key_last($group)]->endMs,
            self::layout($group) ?? [self::text($group)],
        ), $groups);

        return self::extendShortCues($cues, $timelineEndMs);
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

        if (count($words) === 1 || mb_strlen($text) <= self::MAX_LINE_CHARS) {
            return [$text];
        }

        $best = null;
        $bestDifference = PHP_INT_MAX;

        for ($split = 1; $split < count($words); $split++) {
            $first = self::text(array_slice($words, 0, $split));
            $second = self::text(array_slice($words, $split));
            $firstLength = mb_strlen($first);
            $secondLength = mb_strlen($second);

            if ($firstLength <= self::MAX_LINE_CHARS && $secondLength <= self::MAX_LINE_CHARS
                && abs($firstLength - $secondLength) < $bestDifference) {
                $best = [$first, $second];
                $bestDifference = abs($firstLength - $secondLength);
            }
        }

        return $best;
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

        return preg_match(self::CLAUSE_END, $last->text) === 1 && mb_strlen(self::text($current)) > self::SOFT_BREAK_CHARS;
    }

    /**
     * @param  list<Cue>  $cues
     * @return list<Cue>
     */
    private static function extendShortCues(array $cues, ?int $timelineEndMs): array
    {
        foreach ($cues as $index => $cue) {
            if ($cue->endMs - $cue->startMs >= self::MIN_DURATION_MS) {
                continue;
            }

            $limit = isset($cues[$index + 1]) ? $cues[$index + 1]->startMs : ($timelineEndMs ?? PHP_INT_MAX);
            $cues[$index] = $cue->withEnd(max($cue->endMs, min($cue->startMs + self::MIN_DURATION_MS, $limit)));
        }

        return $cues;
    }

    /**
     * @param  list<Word>  $words
     */
    private static function text(array $words): string
    {
        return implode(' ', array_map(static fn (Word $word): string => $word->text, $words));
    }
}
