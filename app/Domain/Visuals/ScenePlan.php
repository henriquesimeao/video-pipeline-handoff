<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

/**
 * One scene image of a video, as planned before generating: `reused` when an image with the same input hash is on
 * disk (no call, estimate `"0.0000"`). `estimatedCostUsd` is null when there is no usable price for the sku.
 *
 * A character scene (decision 104, `character` true) is planned the same way: `clipId` set when it is expected to use
 * a bank clip (no cost, counted as reused; the slot is estimated from the narration until the audio exists, so the
 * scene may still become an image: `imageFallbackUsd` is what that image would cost, null without a usable price),
 * else the reference image prompt.
 *
 * `characterName` is set for the thumbnail art when it is drawn with the channel's character (decision 105).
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
        public ?string $imageFallbackUsd = null,
        public ?string $characterName = null,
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

    /**
     * Whether Gemini may be called for the scene: an image to generate, or a predicted clip that can turn into one when
     * the real audio does not fit it (T18f L5).
     */
    public function needsImage(): bool
    {
        return ! $this->reused || $this->usesClip();
    }
}
