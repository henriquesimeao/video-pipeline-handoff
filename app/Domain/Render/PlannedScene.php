<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Enums\Renderer as RendererName;

/**
 * One scene of the render plan ({@see ScenePlanner::plan()}): its timing, the template that draws it and the
 * variables and media files of its composition.
 *
 * `media` maps a path inside the composition folder (`media/image.jpg`, `media/logo.png`) to the file to copy there
 * (`disk` + `path`) and its sha256. `inputHash` identifies the render: same hash, same MP4 (reuse). `engine` is the
 * engine the scene is planned for: the hash differs per engine, so a render is never reused across engines.
 */
final readonly class PlannedScene
{
    /**
     * @param  array<string, mixed>  $variables
     * @param  array<string, array{disk: string, path: string, checksum: string}>  $media
     */
    public function __construct(
        public string $sceneId,
        public SceneTiming $timing,
        public string $template,
        public array $variables,
        public array $media,
        public int $fps,
        public string $inputHash,
        public RendererName $engine = RendererName::HyperFrames,
    ) {}

    public function frames(): int
    {
        return $this->timing->frames;
    }

    public function durationSeconds(): string
    {
        return $this->timing->durationSeconds($this->fps);
    }

    public function durationMs(): int
    {
        return intdiv($this->timing->frames * 1000 + intdiv($this->fps, 2), $this->fps);
    }
}
