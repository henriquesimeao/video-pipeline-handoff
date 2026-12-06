<?php

declare(strict_types=1);

namespace App\Domain\Render;

use InvalidArgumentException;

/**
 * The Remotion adapter of {@see Renderer} (decisions 7, 102), over the same render service as HyperFrames
 * ({@see RendererClient}): a scene is a `POST /renders` with `engine: "remotion"` ({@see RemotionRenderRequest}), the
 * scene key as `template`, its exact frame count and the same variables as the HyperFrames template. Status, assembly
 * and assembly status are the same endpoints as for HyperFrames: the scene MP4s of both engines go through the same
 * `/assemblies` (same frame rules, same mix), so the comparison is fair.
 *
 * The intermediate bitrate is the one of the HyperFrames scenes (`pipeline.render.scene_video_bitrate`); it is part of
 * the scene's input hash ({@see ScenePlanner}).
 */
final readonly class RemotionRenderer implements Renderer
{
    /** Scene compositions bundled in the renderer image (T16a §2). */
    public const array TEMPLATES = ['image_motion', 'timeline', 'labeled_diagram', 'narrator_card', 'character_clip'];

    public function __construct(private RendererClient $client) {}

    public static function sceneVideoBitrate(): ?string
    {
        return HyperFramesRenderer::sceneVideoBitrate();
    }

    /**
     * @throws InvalidArgumentException when the composition has no template (nothing is sent)
     */
    public function renderScene(SceneComposition $scene): RenderHandle
    {
        if ($scene->template === null) {
            throw new InvalidArgumentException('A Remotion scene needs its template key.');
        }

        $status = $this->client->submit(new RemotionRenderRequest(
            id: $scene->id,
            template: $scene->template,
            compositionDir: $scene->compositionDir,
            output: $scene->output,
            fps: $scene->fps,
            frames: $scene->frames,
            videoBitrate: self::sceneVideoBitrate(),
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
