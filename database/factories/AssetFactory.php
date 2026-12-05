<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AssetType;
use App\Models\Asset;
use App\Models\Video;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: the audio file of scene `s001`, on the local disk.
 *
 * @extends Factory<Asset>
 */
final class AssetFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'video_id' => Video::factory(),
            'pipeline_step_id' => null,
            'type' => AssetType::Audio,
            'scene_key' => 's001',
            'disk' => 'local',
            'path' => 'videos/'.Str::uuid7().'/audio/s001.wav',
            'meta' => ['duration_ms' => fake()->numberBetween(1_000, 60_000)],
            'checksum' => hash('sha256', Str::random(32)),
            'input_hash' => null,
        ];
    }

    /**
     * Audio of a scene, with the hash of its inputs (decision 56).
     */
    public function audio(string $sceneKey = 's001', ?string $inputHash = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'type' => AssetType::Audio,
            'scene_key' => $sceneKey,
            'path' => 'videos/'.Str::uuid7()."/audio/{$sceneKey}.wav",
            'input_hash' => $inputHash ?? hash('sha256', Str::random(32)),
        ]);
    }
}
