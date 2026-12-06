<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Animations\AnimationLibrary;
use App\Enums\AnimationFormat;
use App\Models\Animation;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Rows only (no file): a 2 s, 30 fps, 512×512 Lottie JSON animation, global by default; use `->for($channel)` for a
 * channel animation. Tests that need the file write it themselves or go through
 * {@see AnimationLibrary}.
 *
 * @extends Factory<Animation>
 */
final class AnimationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'channel_id' => null,
            'key' => fake()->unique()->lexify('anim_??????'),
            'name' => fake()->words(2, true),
            'disk' => 'local',
            'path' => fn (): string => sprintf('animations/%s.json', Str::uuid7()),
            'format' => AnimationFormat::Json,
            'frames' => 60,
            'fps' => '30.000',
            'width' => 512,
            'height' => 512,
            'sha256' => hash('sha256', Str::random(32)),
            'size_bytes' => 2_048,
            'loopable' => false,
            'license' => null,
            'source_url' => null,
            'tags' => null,
        ];
    }

    public function loopable(): static
    {
        return $this->state(fn (array $attributes): array => ['loopable' => true]);
    }

    public function dotLottie(): static
    {
        return $this->state(fn (array $attributes): array => [
            'format' => AnimationFormat::Lottie,
            'path' => sprintf('animations/%s.lottie', Str::uuid7()),
        ]);
    }

    public function frames(int $frames, string $fps = '30.000'): static
    {
        return $this->state(fn (array $attributes): array => ['frames' => $frames, 'fps' => $fps]);
    }
}
