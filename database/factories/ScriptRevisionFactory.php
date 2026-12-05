<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Script;
use App\Models\ScriptRevision;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScriptRevision>
 */
final class ScriptRevisionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'script_id' => Script::factory(),
            'revision' => 1,
            'schema_version' => '1.0.0',
            'payload' => fn (array $attributes): array => [
                'schema_version' => '1.0.0',
                'revision' => $attributes['revision'],
                'format' => 'long',
                'language' => 'en-US',
                'target_duration_sec' => 60,
                'title' => fake()->sentence(6),
                'topic' => ['theme' => 'Theme', 'angle' => 'Angle', 'audience' => 'Audience'],
                'scenes' => [
                    [
                        'scene_id' => 's001',
                        'narration' => fake()->sentence(12),
                        'visual' => ['type' => 'stock', 'query' => 'city skyline'],
                    ],
                ],
            ],
            'checksum' => fn (array $attributes): string => hash('sha256', (string) json_encode($attributes['payload'])),
            'imported_at' => now(),
            'warnings' => null,
        ];
    }
}
