<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * Where one scene sits in the final video (decisions 55 and 90, T14e contract), computed by
 * {@see ScenePlanner::timeline()}:
 *
 * - `startMs`/`endMs`: its cut points. The cut between two scenes is in the middle of the pause between their
 *   narrations; the first scene starts at 0 and the last ends `tail_ms` after the end of the narration (T14f M1);
 * - `startFrame`/`frames`: the same cut points aligned to whole frames (`F = round(cut_ms × fps / 1000)`, half up),
 *   so the frames of all scenes add up to the video's frames;
 * - `fadeInMs`/`fadeOutMs`: half of the pause on each side (at most the configured maximum), 0 at the start of the
 *   video and min(maximum, tail) at its end;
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
     * Length in seconds, `frames / fps`, as the template contract writes it into `data-duration` (README "Scene
     * folder"; `framesToSeconds()` in renderer/lib/templates.mjs): 6 decimals, trailing zeros dropped, decimal point,
     * no exponent (`4.366667`, `3.5`, `1`).
     */
    public function durationSeconds(int $fps): string
    {
        return rtrim(rtrim(number_format($this->frames / $fps, 6, '.', ''), '0'), '.');
    }
}
