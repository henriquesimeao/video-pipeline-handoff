<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

/**
 * One scene image of a video, as planned before generating: `reused` when an image with the same input hash is on
 * disk (no call, estimate `"0.0000"`). `estimatedCostUsd` is null when there is no usable price for the sku.
 */
final readonly class ScenePlan
{
    public function __construct(
        public ImagePrompt $prompt,
        public string $inputHash,
        public bool $reused,
        public ?string $estimatedCostUsd,
    ) {}

    public function sceneId(): string
    {
        return $this->prompt->sceneId;
    }
}
