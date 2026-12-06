<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini\Video;

/**
 * A clip returned by Gemini Omni (decision 104): the video bytes (decoded inline data, or downloaded from the file of
 * a `delivery: uri` answer), the MIME type, the tokens billed (`usage`; the estimate when the response had none —
 * then `usage->estimated` is true) and the interaction id.
 *
 * For the spike: `fileUri` is the file URI of a `uri` delivery (null inline), `responseShape` lists which parts of
 * the response were present, `request` and `response` are the request body and the interaction answer without the
 * image and video bytes (written to `request.json` / `response.json`), `filePolls` counts the file status reads.
 */
final readonly class GeneratedVideo
{
    public const string MIME_MP4 = 'video/mp4';

    /**
     * @param  list<string>  $responseShape
     * @param  array<string, mixed>  $request
     * @param  array<array-key, mixed>  $response
     */
    public function __construct(
        public string $bytes,
        public string $mimeType,
        public VideoUsage $usage,
        public ?string $interactionId,
        public string $delivery,
        public ?string $fileUri = null,
        public array $responseShape = [],
        public array $request = [],
        public array $response = [],
        public int $filePolls = 0,
    ) {}

    /**
     * Whether the bytes look like an ISO base media file (MP4/MOV: `ftyp` box at offset 4).
     */
    public function isMp4(): bool
    {
        return strlen($this->bytes) >= 12 && substr($this->bytes, 4, 4) === 'ftyp';
    }

    /**
     * File extension from the bytes: `mp4` for an ISO base media file, `webm` for Matroska/WebM, else from the MIME
     * type (`video/mp4` → `mp4`), else `bin`.
     */
    public function extension(): string
    {
        if ($this->isMp4()) {
            return 'mp4';
        }

        if (str_starts_with($this->bytes, "\x1A\x45\xDF\xA3")) {
            return 'webm';
        }

        return match (strtolower($this->mimeType)) {
            self::MIME_MP4 => 'mp4',
            'video/webm' => 'webm',
            'video/quicktime' => 'mov',
            default => 'bin',
        };
    }
}
