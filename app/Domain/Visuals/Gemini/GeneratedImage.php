<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini;

/**
 * An image returned by Gemini: the decoded bytes, their MIME type and the dimensions read from the PNG/JPEG header.
 *
 * `responseShape` lists which parts of the response were present (e.g. `output_image.data`,
 * `steps[model_output].content[image]`), for the spike: the response format is only partly documented.
 */
final readonly class GeneratedImage
{
    public const string MIME_PNG = 'image/png';

    public const string MIME_JPEG = 'image/jpeg';

    /**
     * @param  list<string>  $responseShape
     */
    public function __construct(
        public string $bytes,
        public string $mimeType,
        public int $width,
        public int $height,
        public array $responseShape = [],
    ) {}

    /**
     * Reads the type and dimensions from the file header (PNG or JPEG only).
     *
     * @param  list<string>  $responseShape
     *
     * @throws GeminiServerError code `invalid_response` when the bytes are not a readable PNG/JPEG
     */
    public static function fromBytes(string $bytes, array $responseShape = []): self
    {
        $info = $bytes === '' ? false : @getimagesizefromstring($bytes);

        if ($info === false || ! in_array($info['mime'], [self::MIME_PNG, self::MIME_JPEG], true) || $info[0] < 1 || $info[1] < 1) {
            throw GeminiServerError::withoutStatus('invalid_response', 'the image is not a readable PNG or JPEG.');
        }

        return new self($bytes, $info['mime'], $info[0], $info[1], $responseShape);
    }

    /**
     * File extension for the MIME type: `png` or `jpg`.
     */
    public function extension(): string
    {
        return $this->mimeType === self::MIME_JPEG ? 'jpg' : 'png';
    }
}
