<?php

declare(strict_types=1);

namespace App\Domain\Animations\Pilot;

use App\Models\Channel;
use App\Models\Video;

/**
 * Everything the pilot needs about one scene of a video ({@see AnimationSceneLoader}): what Claude is told (brief,
 * narration, word times relative to the scene start, length, texts, layout) and what the renderer gets (variables and
 * media of the composition).
 *
 * `words` are the spoken words with their times in seconds from the first frame of the scene's composition (the cut
 * in the middle of the pause before it, decision 90), so the animation can hit them. `frames` / `fps` are the scene's
 * length as the render plan computes it; `durationSeconds` is `frames / fps` as written into `data-duration`.
 */
final readonly class AnimationScene
{
    /**
     * @param  list<array{word: string, start_s: float, end_s: float}>  $words
     * @param  array<string, mixed>  $variables  composition variables (common + brand)
     * @param  array<string, array{disk: string, path: string, checksum: string}>  $media  e.g. the channel logo
     */
    public function __construct(
        public Video $video,
        public Channel $channel,
        public string $sceneId,
        public string $brief,
        public string $layout,
        public string $narration,
        public string $section,
        public string $onScreenText,
        public string $title,
        public int $frames,
        public int $fps,
        public string $durationSeconds,
        public array $words,
        public array $variables,
        public array $media,
        public bool $standaloneTiming = false,
    ) {}
}
