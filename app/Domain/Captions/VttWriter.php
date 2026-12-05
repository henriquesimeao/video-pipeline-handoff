<?php

declare(strict_types=1);

namespace App\Domain\Captions;

/**
 * WebVTT file: `WEBVTT` header, a blank line, then the cues (`HH:MM:SS.mmm --> HH:MM:SS.mmm` and the lines) separated
 * by blank lines, `\n` line endings. `&`, `<` and `>` are escaped as WebVTT requires (so `-->` never appears in a cue).
 */
final class VttWriter
{
    /**
     * @param  list<Cue>  $cues
     */
    public static function write(array $cues): string
    {
        $blocks = [];

        foreach ($cues as $cue) {
            $lines = array_map(
                static fn (string $line): string => str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $line),
                $cue->lines,
            );

            $blocks[] = self::time($cue->startMs).' --> '.self::time($cue->endMs)."\n".implode("\n", $lines)."\n";
        }

        return $blocks === [] ? "WEBVTT\n" : "WEBVTT\n\n".implode("\n", $blocks);
    }

    public static function time(int $ms): string
    {
        return sprintf('%02d:%02d:%02d.%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1_000) % 60, $ms % 1_000);
    }
}
