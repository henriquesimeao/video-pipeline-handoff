<?php

declare(strict_types=1);

namespace App\Domain\Render;

use InvalidArgumentException;

/**
 * Body of `POST /renders` for the Remotion engine (T16a §3, decision 102):
 * `{id, engine: "remotion", template, composition_dir, output, fps, frames, video_bitrate?, variables}`.
 *
 * `composition_dir` holds only the scene's `media/…` (the Remotion project is bundled in the image); `template` is one
 * of the four scene compositions ({@see RemotionRenderer::TEMPLATES}); `frames` is the exact frame count of the MP4,
 * and the service checks `variables.duration_s` = `frames / fps`. Paths are relative to the `local` disk. Ids share
 * one space with the HyperFrames jobs (same id with another engine → 409). `quality` is not sent: its values are not
 * part of the T16a contract, the intermediate quality is set by `video_bitrate` (default 20M in the service).
 */
final readonly class RemotionRenderRequest
{
    public const string ENGINE = 'remotion';

    /**
     * @param  array<string, mixed>  $variables
     *
     * @throws InvalidArgumentException before anything is sent
     */
    public function __construct(
        public string $id,
        public string $template,
        public string $compositionDir,
        public string $output,
        public int $fps,
        public int $frames,
        public ?string $videoBitrate = null,
        public array $variables = [],
    ) {
        if (preg_match(RenderRequest::ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException('Render id must match '.RenderRequest::ID_PATTERN.'.');
        }
        if (! in_array($template, RemotionRenderer::TEMPLATES, true)) {
            throw new InvalidArgumentException('Remotion template must be one of '.implode(', ', RemotionRenderer::TEMPLATES).'.');
        }
        RenderRequest::assertRelative($compositionDir, 'compositionDir');
        RenderRequest::assertRelative($output, 'output');
        if (! str_ends_with($output, '.mp4')) {
            throw new InvalidArgumentException('Render output must be an .mp4 file.');
        }
        if ($fps < 1 || $fps > 240) {
            throw new InvalidArgumentException('Render fps must be between 1 and 240.');
        }
        if ($frames < 1) {
            throw new InvalidArgumentException('A Remotion render needs at least one frame.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'engine' => self::ENGINE,
            'template' => $this->template,
            'composition_dir' => $this->compositionDir,
            'output' => $this->output,
            'fps' => $this->fps,
            'frames' => $this->frames,
            'video_bitrate' => $this->videoBitrate,
            'variables' => (object) $this->variables,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
