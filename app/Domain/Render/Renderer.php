<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * A video renderer (decision 7, CLAUDE.md "Renderizador selecionável"): renders one scene composition to an
 * intermediate MP4 and assembles the scenes with the narration and the track into the delivery file. Both are
 * asynchronous: the call submits and returns a handle with the current status; the caller polls with
 * {@see sceneStatus()} / {@see assemblyStatus()} until it is finished.
 *
 * Submitting is idempotent by id: the same id returns the current status of that job and starts nothing.
 *
 * Implementations: {@see HyperFramesRenderer} and {@see RemotionRenderer} (T16), resolved per engine by
 * {@see RendererFactory}.
 */
interface Renderer
{
    /**
     * @throws RendererException
     */
    public function renderScene(SceneComposition $scene): RenderHandle;

    /**
     * @throws RenderNotFound when the service does not know the id (e.g. its state was lost)
     * @throws RendererException
     */
    public function sceneStatus(RenderHandle $handle): RenderStatus;

    /**
     * @throws RendererException
     */
    public function assemble(Assembly $assembly): RenderHandle;

    /**
     * @throws RenderNotFound when the service does not know the id
     * @throws RendererException
     */
    public function assemblyStatus(RenderHandle $handle): AssemblyStatus;
}
