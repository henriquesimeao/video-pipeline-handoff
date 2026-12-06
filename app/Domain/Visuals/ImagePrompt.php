<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Scripts\ScriptChecksum;

/**
 * What one scene image is generated from: the final prompt sent to Gemini (scene prompt or stock query + channel
 * style + the fixed "no text" suffix), the aspect ratio of the video kind, the image size and the model, for the
 * channel `channelId`.
 *
 * `sourceType` is the scene's `visual.type` (`ai_image`, `ai_video`, `stock`, or `template` for a `labeled_diagram`
 * illustration, decision 89); `basePrompt` is the scene's `prompt` (or `query` for stock, the humanised diagram for a
 * diagram) as written in the script.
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
            // Only when set, so hashes from before the setting existed stay valid.
            ...(is_string($thinking = config('pipeline.visuals.thinking_level')) ? ['thinking_level' => $thinking] : []),
        ]);
    }

    /**
     * Price skus of this image by tokens (decision 88), see {@see ImageCost::skus()}.
     *
     * @return array{output_image: string, output_text: string, input: string}
     */
    public function skus(): array
    {
        return ImageCost::skus($this->model);
    }
}
