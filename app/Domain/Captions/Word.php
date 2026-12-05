<?php

declare(strict_types=1);

namespace App\Domain\Captions;

/**
 * One spoken word with its times in milliseconds: scene-relative from {@see WordTimings}, absolute (from the start
 * of the narration) from {@see CaptionTimeline}. `estimated` is true when the times were not read from exact
 * character timings.
 */
final readonly class Word
{
    public function __construct(
        public string $sceneId,
        public string $text,
        public int $startMs,
        public int $endMs,
        public bool $estimated = false,
    ) {}

    public function shifted(int $offsetMs): self
    {
        return new self($this->sceneId, $this->text, $this->startMs + $offsetMs, $this->endMs + $offsetMs, $this->estimated);
    }
}
