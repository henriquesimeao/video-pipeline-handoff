<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Scripts\ScriptChecksum;

/**
 * What one scene image is generated from: the final prompt sent to Gemini (scene prompt or stock query + channel
 * style + the fixed "no text" suffix), the aspect ratio of the video kind, the image size and the model, for the
 * channel `channelId`.
 *
 * `sourceType` is the scene's `visual.type` (`ai_image`, `ai_video` or `stock`); `basePrompt` is the scene's
 * `prompt` (or `query` for stock) as written in the script.
 */
final readonly class ImagePrompt
{
    public function __construct(
        public string $sceneId,
        public string $sourceType,
        public string $basePrompt,
        public string $text,
        public string $aspectRatio,
        public string $size,
        public string $model,
        public string $channelId,
    ) {}

    /**
     * Reuse key (decisions 56 and 84): sha256 of the canonical JSON of channel id, scene id, final prompt, model,
     * aspect ratio and size. The channel id keeps reuse inside one channel: two channels never share an image.
     */
    public function inputHash(): string
    {
        return ScriptChecksum::forPayload([
            'channel_id' => $this->channelId,
            'scene_id' => $this->sceneId,
            'prompt' => $this->text,
            'model' => $this->model,
            'aspect_ratio' => $this->aspectRatio,
            'image_size' => $this->size,
        ]);
    }

    /**
     * Price sku of this image: `<model>-<size>` in lowercase, e.g. `gemini-nano-banana-2.1-1k`.
     */
    public function sku(): string
    {
        return strtolower($this->model.'-'.$this->size);
    }
}
