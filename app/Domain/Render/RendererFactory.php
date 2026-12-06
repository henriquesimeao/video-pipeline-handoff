<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Enums\Renderer as RendererName;
use Illuminate\Contracts\Container\Container;

/**
 * The {@see Renderer} adapter of an engine (decision 7): HyperFrames or Remotion, both over the same render service.
 * The engine of a render comes from the video (`videos.renderer`) or, for the comparison, the other one.
 */
final readonly class RendererFactory
{
    public function __construct(private Container $container) {}

    public function for(RendererName $engine): Renderer
    {
        return match ($engine) {
            RendererName::HyperFrames => $this->container->make(HyperFramesRenderer::class),
            RendererName::Remotion => $this->container->make(RemotionRenderer::class),
        };
    }
}
