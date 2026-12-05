<?php

declare(strict_types=1);

namespace App\Domain\Captions;

/**
 * One caption: up to two lines shown from `startMs` to `endMs` (absolute), inside one scene.
 */
final readonly class Cue
{
    /**
     * @param  list<string>  $lines
     */
    public function __construct(
        public string $sceneId,
        public int $startMs,
        public int $endMs,
        public array $lines,
    ) {}

    public function withEnd(int $endMs): self
    {
        return new self($this->sceneId, $this->startMs, $endMs, $this->lines);
    }
}
