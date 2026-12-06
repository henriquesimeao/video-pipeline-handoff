<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Visuals\Gemini\GeneratedImage;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;

/**
 * The image of one scene of a video: a `visual` asset with that `scene_key` ({@see SceneImageAssets}).
 */
final readonly class SceneImageSlot implements ImageSlot
{
    public function __construct(private SceneImageAssets $assets, private string $sceneKey) {}

    public function meta(): array
    {
        return [];
    }

    public function findReusable(string $inputHash, Video $video): ?Asset
    {
        return $this->assets->findReusable($inputHash, $video, $this->sceneKey);
    }

    public function write(Video $video, ImagePrompt $prompt, GeneratedImage $image): string
    {
        return $this->assets->write($prompt, $image);
    }

    public function attach(Video $video, PipelineStep $step, string $inputHash, string $path, string $checksum, array $meta): array
    {
        return $this->assets->attach($video, $step, $this->sceneKey, $inputHash, $path, $checksum, $meta);
    }

    public function attachReused(Video $video, PipelineStep $step, Asset $source): array
    {
        return $this->assets->attachReused($video, $step, $this->sceneKey, $source);
    }
}
