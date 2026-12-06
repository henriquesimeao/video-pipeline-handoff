<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Visuals\Gemini\GeneratedImage;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;

/**
 * The image of a character scene drawn from the character's references (decision 104): a `visual` asset of the scene,
 * like a scene image ({@see SceneImageSlot}), with `meta.kind` `image` and `meta.manual` (the owner asked for the
 * image: «Usar imagem» or «Refazer imagem»; a later run of the step keeps it instead of choosing a clip).
 */
final readonly class CharacterImageSlot implements ImageSlot
{
    public const string KIND = CharacterChoice::KIND_IMAGE;

    public function __construct(private SceneImageAssets $assets, private string $sceneKey, private bool $manual) {}

    public function meta(): array
    {
        return ['kind' => self::KIND, 'manual' => $this->manual];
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
        return $this->assets->attachReused($video, $step, $this->sceneKey, $source, $this->meta());
    }
}
