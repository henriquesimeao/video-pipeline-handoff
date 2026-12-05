<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Renderer;
use App\Models\Channel;
use App\Models\Character;
use App\Models\Voice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Channel>
 */
final class ChannelFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $slug = fake()->unique()->slug(3);

        return [
            'name' => ucwords(str_replace('-', ' ', $slug)),
            'slug' => $slug,
            'language' => 'en-US',
            'voice_id' => Voice::factory(),
            'character_id' => null,
            'default_renderer' => Renderer::HyperFrames,
            'style' => [
                'colors' => ['primary' => '#1e40af', 'background' => '#0f172a'],
                'fonts' => ['heading' => 'Inter', 'body' => 'Inter'],
                'logo' => null,
            ],
            'bible' => fake()->paragraph(),
            'youtube_channel_ref' => null,
            'budget_long_usd' => '20.00',
            'budget_short_usd' => '1.00',
        ];
    }

    public function withCharacter(?Character $character = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'character_id' => $character ?? Character::factory(),
        ]);
    }
}
