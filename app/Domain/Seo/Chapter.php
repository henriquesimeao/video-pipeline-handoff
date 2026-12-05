<?php

declare(strict_types=1);

namespace App\Domain\Seo;

/**
 * One YouTube chapter: a title and its start in the video.
 */
final readonly class Chapter
{
    public function __construct(
        public string $title,
        public int $startMs,
    ) {}

    /**
     * Start as YouTube reads it: `m:ss` below one hour (`0:00`, `12:05`), `h:mm:ss` from one hour (`1:02:03`).
     * Milliseconds are truncated.
     */
    public function timestamp(): string
    {
        $seconds = intdiv(max(0, $this->startMs), 1_000);
        $hours = intdiv($seconds, 3_600);
        $minutes = intdiv($seconds % 3_600, 60);
        $rest = $seconds % 60;

        return $hours > 0
            ? sprintf('%d:%02d:%02d', $hours, $minutes, $rest)
            : sprintf('%d:%02d', $minutes, $rest);
    }

    /**
     * The description line, e.g. `0:00 Intro`.
     */
    public function line(): string
    {
        return $this->timestamp().' '.$this->title;
    }
}
