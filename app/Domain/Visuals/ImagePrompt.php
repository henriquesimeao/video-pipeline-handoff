<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Scripts\ScriptChecksum;

/**
 * What one scene image is generated from: the final prompt sent to Gemini (scene prompt or stock query + channel
 * style + the fixed "no text" suffix), the aspect ratio of the video kind, the image size and the model, for the
 * channel `channelId`.
 *
 * `sourceType` is the scene's `visual.type` (`ai_image`, `ai_video`, `stock`, `template` for a `labeled_diagram`
 * illustration, decision 89, or `character` for a character scene drawn from the character's references, decision
 * 104); `basePrompt` is the scene's `prompt` (or `query` for stock, the humanised diagram for a diagram, the
 * expression descriptions for a character) as written in the script.
 *
 * `references` are images sent with the prompt as inline parts, in order (a character scene: the approved sheet,
 * then the set); empty for every other image.
 */
final readonly class ImagePrompt
{
    /**
     * @param  list<ImageReference>  $references
     */
    public function __construct(
        public string $sceneId,
        public string $sourceType,
        public string $basePrompt,
        public string $text,
        public string $aspectRatio,
        public string $size,
        public string $model,
        public string $channelId,
        public array $references = [],
    ) {}

    /**
     * Reuse key (decisions 56 and 84): sha256 of the canonical JSON of channel id, scene id, final prompt, model,
     * aspect ratio and size, plus the sha256 of each reference image in order when there are any (decision 104). The
     * channel id keeps reuse inside one channel: two channels never share an image. An image without references keeps
     * the hash it had before references existed.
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
            ...($this->references === [] ? [] : [
                'references' => array_map(
                    static fn (ImageReference $reference): string => $reference->sha256,
                    $this->references,
                ),
                // The images above the size limit are sent downscaled (T18f L7): the settings are part of the input.
                'reference_downscale' => ReferenceImageFitter::parameters(),
            ]),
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
