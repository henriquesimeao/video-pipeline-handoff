<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * One scene composition to render (T14c): a folder written by {@see SceneCompositionWriter} (template, `_shared/`,
 * `media/`, the root `data-duration` set to `frames / fps`), its variables and the intermediate MP4 to write. Paths
 * are relative to the `local` disk (the service's MEDIA_ROOT). `frames` is what the render must contain.
 */
final readonly class SceneComposition
{
    /**
     * @param  array<string, mixed>  $variables
     */
    public function __construct(
        public string $id,
        public string $compositionDir,
        public string $output,
        public int $fps,
        public int $frames,
        public array $variables,
    ) {}
}
