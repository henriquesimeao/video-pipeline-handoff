<?php

declare(strict_types=1);

namespace App\Domain\Render;

use InvalidArgumentException;

/**
 * Body of `POST /assemblies` (T14a/T14e contract): the scene MP4s in order with their frame counts, the full
 * narration, the track (optional: no track, no music, decision 83) and the delivery file to write. Paths are
 * relative to the `local` disk. Every other setting (bitrate, GOP, loudness, ducking, crossfade) keeps the service
 * defaults, which are decisions 68 and 75.
 *
 * `scenes` are sent as `{path, frames}`: the service fails with `frame_mismatch` when a scene file, or the joined
 * video, does not have the expected number of frames.
 */
final readonly class Assembly
{
    /**
     * @param  list<array{path: string, frames: int}>  $scenes
     *
     * @throws InvalidArgumentException before anything is sent
     */
    public function __construct(
        public string $id,
        public array $scenes,
        public string $narration,
        public ?string $music,
        public string $output,
        public int $fps = 30,
    ) {
        if (preg_match(RenderRequest::ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException('Assembly id must match '.RenderRequest::ID_PATTERN.'.');
        }
        if ($scenes === []) {
            throw new InvalidArgumentException('An assembly needs at least one scene.');
        }
        foreach ($scenes as $index => $scene) {
            RenderRequest::assertRelative($scene['path'], "scenes[{$index}]");
            if ($scene['frames'] < 1) {
                throw new InvalidArgumentException("Assembly scenes[{$index}] must have at least one frame.");
            }
        }
        RenderRequest::assertRelative($narration, 'narration');
        if ($music !== null) {
            RenderRequest::assertRelative($music, 'music');
        }
        RenderRequest::assertRelative($output, 'output');
        if (! str_ends_with($output, '.mp4')) {
            throw new InvalidArgumentException('Assembly output must be an .mp4 file.');
        }
    }

    public function totalFrames(): int
    {
        return array_sum(array_column($this->scenes, 'frames'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'scenes' => array_map(static fn (array $scene): array => ['path' => $scene['path'], 'frames' => $scene['frames']], $this->scenes),
            'narration' => $this->narration,
            'music' => $this->music,
            'output' => $this->output,
            'fps' => $this->fps,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
