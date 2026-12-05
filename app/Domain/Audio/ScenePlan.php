<?php

declare(strict_types=1);

namespace App\Domain\Audio;

/**
 * One scene in the «Produzir» confirmation: credits and estimate are 0 / `"0.0000"` when the audio will be reused.
 * `estimatedCostUsd` is null when there is no usable `elevenlabs` / `tts-credit` price.
 */
final readonly class ScenePlan
{
    public function __construct(
        public string $sceneId,
        public int $characters,
        public int $credits,
        public bool $reused,
        public bool $tooLong,
        public ?string $estimatedCostUsd,
    ) {}
}
