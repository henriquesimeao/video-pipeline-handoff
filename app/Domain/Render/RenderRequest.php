<?php

declare(strict_types=1);

namespace App\Domain\Render;

use InvalidArgumentException;

/**
 * Body of `POST /renders`. Paths are relative to the service's MEDIA_ROOT, which is the `local` disk root
 * (`storage/app/private`), so a disk path such as `renders/<id>/composition` can be passed as is.
 *
 * The id makes the call idempotent: submitting a known id returns that job's current status and starts nothing,
 * so a retry after a failed job needs a new id.
 *
 * `quality` defaults to `delivery` (H.264 High, decision 75); the final delivery encode (bitrate, GOP, audio) is
 * T14's job. `workers` null lets the service use its default (1, decision 86); the service refuses more than 1
 * worker for compositions longer than 120 s.
 */
final readonly class RenderRequest
{
    /** Same rule as the service (`renderer/lib/args.mjs`). */
    public const string ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/';

    public const array QUALITIES = ['draft', 'looks', 'delivery', 'standard', 'high'];

    public const string DEFAULT_QUALITY = 'delivery';

    /**
     * @param  array<string, mixed>  $variables  composition variables (`hyperframes render --variables-file`)
     *
     * @throws InvalidArgumentException before anything is sent
     */
    public function __construct(
        public string $id,
        public string $compositionDir,
        public string $output,
        public string $composition = 'index.html',
        public int $fps = 30,
        public ?string $quality = self::DEFAULT_QUALITY,
        public ?int $workers = null,
        public ?string $videoBitrate = null,
        public array $variables = [],
    ) {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException('Render id must match '.self::ID_PATTERN.'.');
        }
        self::assertRelative($compositionDir, 'compositionDir');
        self::assertRelative($output, 'output');
        self::assertRelative($composition, 'composition');
        if (! str_ends_with($output, '.mp4')) {
            throw new InvalidArgumentException('Render output must be an .mp4 file.');
        }
        if ($fps < 1 || $fps > 240) {
            throw new InvalidArgumentException('Render fps must be between 1 and 240.');
        }
        if ($quality !== null && ! in_array($quality, self::QUALITIES, true)) {
            throw new InvalidArgumentException('Render quality must be one of '.implode(', ', self::QUALITIES).'.');
        }
        if ($workers !== null && ($workers < 1 || $workers > 24)) {
            throw new InvalidArgumentException('Render workers must be between 1 and 24.');
        }
    }

    /**
     * Relative path without `..` segments, backslashes or NUL (the service checks again, including symlinks).
     */
    public static function assertRelative(string $path, string $field): void
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || str_contains($path, "\0")
            || in_array('..', explode('/', $path), true)) {
            throw new InvalidArgumentException("Render {$field} must be a path relative to the local disk, without '..'.");
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'composition_dir' => $this->compositionDir,
            'composition' => $this->composition,
            'output' => $this->output,
            'fps' => $this->fps,
            'quality' => $this->quality,
            'workers' => $this->workers,
            'video_bitrate' => $this->videoBitrate,
            'variables' => $this->variables === [] ? null : (object) $this->variables,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
