<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini\Video;

use InvalidArgumentException;

/**
 * A reference image sent inline to Gemini Omni (decision 104): the bytes, the MIME type and dimensions read from the
 * file header (PNG, JPEG or WebP only) and a label for the request summary (e.g. the character image role).
 *
 * The bytes go only into the request body; {@see summary()} describes the image without them.
 */
final readonly class ReferenceImage
{
    /** @var list<string> */
    public const array MIME_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    private function __construct(
        public string $bytes,
        public string $mimeType,
        public int $width,
        public int $height,
        public string $label,
    ) {}

    /**
     * @throws InvalidArgumentException when the bytes are not a readable PNG, JPEG or WebP
     */
    public static function fromBytes(string $bytes, string $label = ''): self
    {
        $info = $bytes === '' ? false : @getimagesizefromstring($bytes);

        if ($info === false || ! in_array($info['mime'], self::MIME_TYPES, true) || $info[0] < 1 || $info[1] < 1) {
            throw new InvalidArgumentException(sprintf('The reference image «%s» is not a readable PNG, JPEG or WebP.', $label));
        }

        return new self($bytes, $info['mime'], $info[0], $info[1], $label);
    }

    public function sha256(): string
    {
        return hash('sha256', $this->bytes);
    }

    /**
     * The inline image part of the interaction input.
     *
     * @return array{type: 'image', data: string, mime_type: string}
     */
    public function part(): array
    {
        return ['type' => 'image', 'data' => base64_encode($this->bytes), 'mime_type' => $this->mimeType];
    }

    /**
     * {@see part()} without the bytes, for `request.json` and logs.
     *
     * @return array{type: 'image', mime_type: string, label: string, width: int, height: int, bytes: int, sha256: string}
     */
    public function summary(): array
    {
        return [
            'type' => 'image',
            'mime_type' => $this->mimeType,
            'label' => $this->label,
            'width' => $this->width,
            'height' => $this->height,
            'bytes' => strlen($this->bytes),
            'sha256' => $this->sha256(),
        ];
    }
}
