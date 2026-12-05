<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini;

/**
 * An image returned by Gemini: the decoded bytes, their MIME type, the dimensions read from the PNG/JPEG header and
 * the tokens billed for it (`usage`: from the response's `usage`, or the estimate of one image when the response
 * had none — then `usage->estimated` is true; decision 88).
 *
 * `responseShape` lists which parts of the response were present (e.g. `output_image.data`,
 * `steps[model_output].content[image]`, `usage`), for the spike: the response format is only partly documented.
 */
final readonly class GeneratedImage
{
    public const string MIME_PNG = 'image/png';

    public const string MIME_JPEG = 'image/jpeg';

    /** Largest width or height accepted (4K images are 4096 px on the long side at most). */
    public const int MAX_DIMENSION = 4096;

    /**
     * @param  list<string>  $responseShape
     */
    public function __construct(
        public string $bytes,
        public string $mimeType,
        public int $width,
        public int $height,
        public GeminiUsage $usage,
        public array $responseShape = [],
    ) {}

    /**
     * Reads the type and dimensions from the file header (PNG or JPEG only), refuses images above
     * {@see MAX_DIMENSION} px (checked before decoding, so a huge header never allocates the pixels), then decodes
     * the whole image with GD so a truncated or corrupt file is refused too.
     *
     * @param  list<string>  $responseShape
     *
     * @throws GeminiInvalidResponse when the bytes are not a usable PNG/JPEG
     */
    public static function fromBytes(string $bytes, GeminiUsage $usage, array $responseShape = []): self
    {
        $info = $bytes === '' ? false : @getimagesizefromstring($bytes);

        if ($info === false || ! in_array($info['mime'], [self::MIME_PNG, self::MIME_JPEG], true) || $info[0] < 1 || $info[1] < 1) {
            throw GeminiInvalidResponse::because('the image is not a readable PNG or JPEG.');
        }

        if ($info[0] > self::MAX_DIMENSION || $info[1] > self::MAX_DIMENSION) {
            throw GeminiInvalidResponse::because(sprintf('the image is %d×%d px; the maximum is %d px per side.', $info[0], $info[1], self::MAX_DIMENSION));
        }

        $decoded = @imagecreatefromstring($bytes);
        if ($decoded === false) {
            throw GeminiInvalidResponse::because('the image data is corrupt (GD cannot decode it).');
        }

        unset($decoded);

        return new self($bytes, $info['mime'], $info[0], $info[1], $usage, $responseShape);
    }

    /**
     * Whether width/height is within `$tolerance` (relative) of the `w:h` aspect ratio.
     */
    public function matchesAspectRatio(string $aspectRatio, float $tolerance): bool
    {
        [$w, $h] = array_map(intval(...), explode(':', $aspectRatio, 2) + [1 => '0']);

        if ($w < 1 || $h < 1) {
            return false;
        }

        return abs(($this->width / $this->height) / ($w / $h) - 1) <= $tolerance;
    }

    /**
     * File extension for the MIME type: `png` or `jpg`.
     */
    public function extension(): string
    {
        return $this->mimeType === self::MIME_JPEG ? 'jpg' : 'png';
    }
}
