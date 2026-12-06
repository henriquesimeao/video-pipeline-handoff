<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * The HyperFrames adapter of {@see Renderer} (decisions 70, 79, 92), over the internal render service
 * ({@see RendererClient}). A scene is a `POST /renders` of its composition folder at `pipeline.render.scene_quality`
 * (H.264 High) and `scene_video_bitrate` (a high-rate intermediate: the delivery encode of decision 75 is done by
 * `/assemblies`), with the service's default of 1 worker (decision 86).
 */
final readonly class HyperFramesRenderer implements Renderer
{
    public function __construct(private RendererClient $client) {}

    public function renderScene(SceneComposition $scene): RenderHandle
    {
        $quality = config('pipeline.render.scene_quality');
        $bitrate = config('pipeline.render.scene_video_bitrate');

        $status = $this->client->submit(new RenderRequest(
            id: $scene->id,
            compositionDir: $scene->compositionDir,
            output: $scene->output,
            fps: $scene->fps,
            quality: is_string($quality) && in_array($quality, RenderRequest::QUALITIES, true) ? $quality : 'high',
            videoBitrate: is_string($bitrate) && $bitrate !== '' ? $bitrate : null,
            variables: $scene->variables,
        ));

        return RenderHandle::scene($scene->id, $status);
    }

    public function sceneStatus(RenderHandle $handle): RenderStatus
    {
        return $this->client->status($handle->id);
    }

    public function assemble(Assembly $assembly): RenderHandle
    {
        return RenderHandle::assembly($assembly->id, $this->client->assemble($assembly));
    }

    public function assemblyStatus(RenderHandle $handle): AssemblyStatus
    {
        return $this->client->assemblyStatus($handle->id);
    }
}
