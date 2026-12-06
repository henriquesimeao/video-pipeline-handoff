<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * `GET /health`: tool versions inside the renderer image (null when a tool did not answer). `remotion` is the version
 * of the Remotion engine and `remotion_bundle` the sha256 of the content of the Remotion bundle built into the image
 * (T16a; both null on an image built before it, `remotion_bundle` null when the bundle is missing). `ok` is the
 * service's own verdict: false as soon as any tool or the bundle is missing, so it does not say which engine works
 * ({@see RendererHealthCheck::engineProblem()}).
 */
final readonly class RendererHealth
{
    public function __construct(
        public bool $ok,
        public ?string $hyperframes,
        public ?string $ffmpeg,
        public ?string $chromium,
        public ?string $remotion = null,
        public ?string $remotionBundle = null,
    ) {}

    public static function fromApi(mixed $data): self
    {
        if (! is_array($data)) {
            throw RendererServerError::withoutStatus('invalid_response', 'health answer is not an object.');
        }

        $string = static fn (string $key): ?string => is_string($data[$key] ?? null) && $data[$key] !== '' ? $data[$key] : null;
        $bundle = $string('remotion_bundle');

        return new self(
            ok: ($data['ok'] ?? false) === true,
            hyperframes: $string('hyperframes'),
            ffmpeg: $string('ffmpeg'),
            chromium: $string('chromium'),
            remotion: $string('remotion'),
            remotionBundle: $bundle !== null && preg_match('/^[0-9a-f]{64}$/', $bundle) === 1 ? $bundle : null,
        );
    }
}
