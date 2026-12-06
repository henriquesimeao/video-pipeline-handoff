<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

/**
 * One scene image of a video, as planned before generating: `reused` when an image with the same input hash is on
 * disk (no call, estimate `"0.0000"`). `estimatedCostUsd` is null when there is no usable price for the sku.
 *
 * A character scene (decision 104, `character` true) is planned the same way: `clipId` set when it is expected to use
 * a bank clip (no cost, counted as reused; the slot is estimated from the narration until the audio exists), else
 * the reference image prompt.
 */
final readonly class ScenePlan
{
    public function __construct(
        public ImagePrompt $prompt,
        public string $inputHash,
        public bool $reused,
        public ?string $estimatedCostUsd,
        public ?string $clipId = null,
        public bool $character = false,
    ) {}

    public function sceneId(): string
    {
        return $this->prompt->sceneId;
    }

    /**
     * Whether the scene is expected to use a clip of the character's bank.
     */
    public function usesClip(): bool
    {
        return $this->clipId !== null;
    }
}
