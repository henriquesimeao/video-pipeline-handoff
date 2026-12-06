<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * `GET /health`: tool versions inside the renderer image (null when a tool did not answer). `remotion` is the version
 * of the Remotion engine (T16a; null on an image built before it, or when its bundle is missing).
 */
final readonly class RendererHealth
{
    public function __construct(
        public bool $ok,
        public ?string $hyperframes,
        public ?string $ffmpeg,
        public ?string $chromium,
        public ?string $remotion = null,
    ) {}

    public static function fromApi(mixed $data): self
    {
        if (! is_array($data)) {
            throw RendererServerError::withoutStatus('invalid_response', 'health answer is not an object.');
        }

        $string = static fn (string $key): ?string => is_string($data[$key] ?? null) && $data[$key] !== '' ? $data[$key] : null;

        return new self(
            ok: ($data['ok'] ?? false) === true,
            hyperframes: $string('hyperframes'),
            ffmpeg: $string('ffmpeg'),
            chromium: $string('chromium'),
            remotion: $string('remotion'),
        );
    }
}
