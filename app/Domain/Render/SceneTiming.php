<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * Where one scene sits in the final video (decisions 55 and 90, T14e contract), computed by
 * {@see ScenePlanner::timeline()}:
 *
 * - `startMs`/`endMs`: its cut points. The cut between two scenes is in the middle of the pause between their
 *   narrations; the first scene starts at 0 and the last ends at the end of the narration;
 * - `startFrame`/`frames`: the same cut points aligned to whole frames (`F = round(cut_ms × fps / 1000)`, half up),
 *   so the frames of all scenes add up to the narration's frames;
 * - `fadeInMs`/`fadeOutMs`: half of the pause on each side (at most the configured maximum), 0 at the start of the
 *   video and the configured last fade at its end;
 * - `audioStartMs`/`audioEndMs`: where the scene's narration plays in the full narration.
 */
final readonly class SceneTiming
{
    public function __construct(
        public int $index,
        public int $audioStartMs,
        public int $audioEndMs,
        public float $startMs,
        public float $endMs,
        public int $startFrame,
        public int $frames,
        public int $fadeInMs,
        public int $fadeOutMs,
    ) {}

    /**
     * Length in seconds, `frames / fps`, with 6 decimals (decimal point, no exponent): the root `data-duration` of
     * the composition and the `duration_s` variable.
     */
    public function durationSeconds(int $fps): string
    {
        return number_format($this->frames / $fps, 6, '.', '');
    }
}
