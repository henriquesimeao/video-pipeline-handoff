<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Voice;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Voice>
 */
final class VoiceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->firstName(),
            'provider' => 'elevenlabs',
            'provider_voice_id' => Str::random(20),
            'model_id' => 'eleven_multilingual_v2',
            'language' => 'en-US',
            'settings' => [
                'stability' => 0.5,
                'similarity_boost' => 0.75,
                'style' => 0.0,
                'use_speaker_boost' => true,
            ],
            'pronunciation_dict' => null,
        ];
    }
}
