<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * Answer of the render service's `POST /probe` (T18b §1): what `ffprobe` read from a video file on the media volume.
 * `frames` is the stream's frame count (`nb_frames`, or counted when the container has none); `fps` its frame rate.
 */
final readonly class MediaProbe
{
    public function __construct(
        public int $durationMs,
        public int $frames,
        public float $fps,
        public int $width,
        public int $height,
        public string $codec,
        public ?string $pixFmt,
        public bool $hasAudio,
    ) {}

    /**
     * @throws RendererServerError when the answer lacks a field or has an impossible value
     */
    public static function fromApi(mixed $data): self
    {
        $data = is_array($data) ? $data : [];
        $int = static fn (string $key): ?int => is_int($data[$key] ?? null) ? $data[$key]
            : (is_float($data[$key] ?? null) && is_finite($data[$key]) && floor($data[$key]) === $data[$key] ? (int) $data[$key] : null);

        $duration = $int('duration_ms');
        $frames = $int('frames');
        $width = $int('width');
        $height = $int('height');
        $fps = is_int($data['fps'] ?? null) || is_float($data['fps'] ?? null) ? (float) $data['fps'] : null;
        $codec = is_string($data['codec'] ?? null) ? $data['codec'] : null;

        if ($duration === null || $duration < 1 || $frames === null || $frames < 1 || $width === null || $width < 1
            || $height === null || $height < 1 || $fps === null || ! is_finite($fps) || $fps <= 0 || $fps > 1_000 || $codec === null) {
            throw RendererServerError::withoutStatus('invalid_response', 'probe answer without duration, frames, size, fps or codec.');
        }

        return new self(
            durationMs: $duration,
            frames: $frames,
            fps: $fps,
            width: $width,
            height: $height,
            codec: $codec,
            pixFmt: is_string($data['pix_fmt'] ?? null) ? $data['pix_fmt'] : null,
            hasAudio: ($data['has_audio'] ?? false) === true,
        );
    }
}
