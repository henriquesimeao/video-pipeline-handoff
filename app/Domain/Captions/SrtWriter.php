<?php

declare(strict_types=1);

namespace App\Domain\Captions;

/**
 * SubRip file: 1-based index, `HH:MM:SS,mmm --> HH:MM:SS,mmm`, the cue lines, a blank line between cues,
 * `\n` line endings. Text is written as is.
 */
final class SrtWriter
{
    /**
     * @param  list<Cue>  $cues
     */
    public static function write(array $cues): string
    {
        $blocks = [];

        foreach ($cues as $index => $cue) {
            $blocks[] = ($index + 1)."\n"
                .self::time($cue->startMs).' --> '.self::time($cue->endMs)."\n"
                .implode("\n", $cue->lines)."\n";
        }

        return implode("\n", $blocks);
    }

    public static function time(int $ms): string
    {
        return sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1_000) % 60, $ms % 1_000);
    }
}
