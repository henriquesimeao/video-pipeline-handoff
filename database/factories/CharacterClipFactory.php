<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Characters\CharacterClips;
use App\Enums\CharacterClipSource;
use App\Models\Character;
use App\Models\CharacterClip;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Rows only (no file): an 8 s, 720p, 24 fps clip of a reference character. Tests that need the file go through
 * {@see CharacterClips} or write it themselves.
 *
 * @extends Factory<CharacterClip>
 */
final class CharacterClipFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'character_id' => Character::factory()->reference(),
            'disk' => 'local',
            'path' => fn (array $attributes): string => sprintf('characters/%s/clips/%s.mp4', $attributes['character_id'], Str::lower((string) Str::ulid())),
            'duration_ms' => 8_000,
            'frames' => 192,
            'width' => 1280,
            'height' => 720,
            'fps' => '24.000',
            'sha256' => hash('sha256', Str::random(32)),
            'codes' => [],
            'label' => null,
            'reusable' => true,
            'source' => CharacterClipSource::Upload,
            'prompt' => null,
            'meta' => ['codec' => 'h264', 'pix_fmt' => 'yuv420p', 'has_audio' => false],
        ];
    }

    /**
     * @param  list<string>  $codes
     */
    public function codes(array $codes): static
    {
        return $this->state(fn (array $attributes): array => ['codes' => $codes]);
    }

    public function duration(int $milliseconds): static
    {
        return $this->state(fn (array $attributes): array => [
            'duration_ms' => $milliseconds,
            'frames' => intdiv($milliseconds * 24, 1000),
        ]);
    }

    public function notReusable(): static
    {
        return $this->state(fn (array $attributes): array => ['reusable' => false]);
    }
}
