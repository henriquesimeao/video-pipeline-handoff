<?php

declare(strict_types=1);

namespace App\Domain\Seo;

/**
 * Text operations on a video description that touch only the chapters block the system generated, never the
 * owner's text (decision 69, T13b review M1/M2).
 *
 * - A chapters block is a run of lines `m:ss Title` built by {@see ChapterBuilder::block()}.
 * - {@see replaceBlock()} looks for the exact stored block as whole lines (line breaks `\n` or `\r\n`), and acts only
 *   when it is found exactly once; anything else (edited, removed, duplicated by the owner) gives null and the
 *   description is left alone.
 * - {@see hasChapterList()} recognises a chapter list someone else wrote: a line starting with `0:00` or `00:00`
 *   (also `0:00:00`/`00:00:00`) followed right away by at least 2 more lines starting with a timestamp.
 */
final class SeoDescription
{
    /** First line of a chapter list: 0:00, 00:00, 0:00:00 or 00:00:00 at the start of the line. */
    private const string FIRST_LINE = '/^[ \t]*(?:0{1,2}:)?0{1,2}:00(?!\d)/';

    /** Any line starting with a timestamp (m:ss, mm:ss, h:mm:ss, hh:mm:ss). */
    private const string TIMESTAMP_LINE = '/^[ \t]*(?:\d{1,2}:)?\d{1,2}:\d{2}(?!\d)/';

    /** Timestamp lines after the first one needed to call it a list. */
    private const int MIN_FOLLOWING_LINES = 2;

    /**
     * `$description` + a blank line + `$block` (only the block when the description is blank; unchanged when the
     * block is empty).
     */
    public static function append(string $description, string $block): string
    {
        return match (true) {
            $block === '' => $description,
            trim($description) === '' => $block,
            default => $description."\n\n".$block,
        };
    }

    /**
     * How many times `$block` appears in `$description` as whole lines.
     */
    public static function occurrences(string $description, string $block): int
    {
        if ($block === '') {
            return 0;
        }

        return (int) preg_match_all(self::blockPattern($block), $description);
    }

    /**
     * `$description` with the single whole-line occurrence of `$oldBlock` replaced by `$newBlock` (same line breaks
     * as the match). An empty `$newBlock` removes the old block and the blank line that separated it from the text.
     * Null when `$oldBlock` is empty or not found exactly once: the caller leaves the description as it is.
     */
    public static function replaceBlock(string $description, string $oldBlock, string $newBlock): ?string
    {
        if ($oldBlock === '' || preg_match_all(self::blockPattern($oldBlock), $description, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        [$found, $offset] = $matches[0][0];
        $before = substr($description, 0, $offset);
        $after = substr($description, $offset + strlen($found));

        if ($newBlock === '') {
            if ($before === '') {
                return (string) preg_replace('/^(?:\r?\n){1,2}/', '', $after);
            }

            return (string) preg_replace('/(?:\r?\n){1,2}$/', '', $before).$after;
        }

        $lineBreak = str_contains($found, "\r\n") ? "\r\n" : "\n";

        return $before.str_replace("\n", $lineBreak, $newBlock).$after;
    }

    /**
     * Whether the text already has a chapter list (see the class docblock).
     */
    public static function hasChapterList(string $text): bool
    {
        $lines = preg_split('/\R/u', $text);
        $lines = $lines === false ? [$text] : $lines;
        $count = count($lines);

        for ($index = 0; $index < $count; $index++) {
            if (preg_match(self::FIRST_LINE, $lines[$index]) !== 1) {
                continue;
            }

            $following = 0;
            for ($next = $index + 1; $next < $count && preg_match(self::TIMESTAMP_LINE, $lines[$next]) === 1; $next++) {
                $following++;
            }

            if ($following >= self::MIN_FOLLOWING_LINES) {
                return true;
            }
        }

        return false;
    }

    /**
     * The block's lines, each quoted, joined by `\r?\n`, starting at a line start and ending at a line end.
     */
    private static function blockPattern(string $block): string
    {
        $lines = array_map(static fn (string $line): string => preg_quote($line, '/'), explode("\n", $block));

        return '/(?<![^\n])'.implode('\r?\n', $lines).'(?![^\r\n])/u';
    }
}
