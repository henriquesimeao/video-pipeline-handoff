<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * `GET /health`: tool versions inside the renderer image (null when a tool did not answer). `remotion` is the version
 * of the Remotion engine and `remotion_bundle` the sha256 of the content of the Remotion bundle built into the image
 * (T16a; both null on an image built before it, `remotion_bundle` null when the bundle is missing). `ok` is the
 * service's own verdict: false as soon as any tool or the bundle is missing, so it does not say which engine works
 * ({@see RendererHealthCheck::engineProblem()}).
 *
 * `clip_fit` (T18g) is the sha256 of how the service fits a character clip to its scene; it enters the input hash of a
 * `character_clip` scene and is not part of `ok`. Null on an older image, or when it is not a sha256.
 *
 * `dotlottie` (T22b, decision 107) is the pinned version of the dotLottie player the service writes into the
 * `lottie` compositions (null when its files are missing, or on an older image); it enters the input hash of a
 * `lottie` scene and is not part of `ok`.
 *
 * `three` (T24b, decision 110) is the version of three.js the service writes into the `generated_animation`
 * compositions (null when its files are missing, or on an older image); not part of `ok`. It arrived with `/lint`
 * (same image), so null also means "no `/lint`": the animation pilot refuses to start without it.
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
        public ?string $clipFit = null,
        public ?string $dotlottie = null,
        public ?string $three = null,
    ) {}

    public static function fromApi(mixed $data): self
    {
        if (! is_array($data)) {
            throw RendererServerError::withoutStatus('invalid_response', 'health answer is not an object.');
        }

        $string = static fn (string $key): ?string => is_string($data[$key] ?? null) && $data[$key] !== '' ? $data[$key] : null;
        $bundle = $string('remotion_bundle');
        $clipFit = $string('clip_fit');

        return new self(
            ok: ($data['ok'] ?? false) === true,
            hyperframes: $string('hyperframes'),
            ffmpeg: $string('ffmpeg'),
            chromium: $string('chromium'),
            remotion: $string('remotion'),
            remotionBundle: $bundle !== null && preg_match('/^[0-9a-f]{64}$/', $bundle) === 1 ? $bundle : null,
            clipFit: $clipFit !== null && preg_match('/^[0-9a-f]{64}$/', $clipFit) === 1 ? $clipFit : null,
            dotlottie: $string('dotlottie'),
            three: $string('three'),
        );
    }
}
