<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Characters\CharacterImages;
use App\Enums\CharacterImageRole;
use App\Models\Character;
use App\Models\CharacterImage;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Rows only (no file). Tests that need the file go through {@see CharacterImages}.
 *
 * @extends Factory<CharacterImage>
 */
final class CharacterImageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'character_id' => Character::factory()->reference(),
            'role' => CharacterImageRole::Sheet,
            'disk' => 'local',
            'path' => fn (array $attributes): string => sprintf(
                'characters/%s/%s-%s.png',
                $attributes['character_id'],
                $attributes['role'] instanceof CharacterImageRole ? $attributes['role']->value : $attributes['role'],
                Str::lower((string) Str::ulid()),
            ),
            'width' => 1376,
            'height' => 768,
            'mime' => 'image/png',
            'sha256' => hash('sha256', Str::random(32)),
            'approved' => false,
            'label' => null,
        ];
    }

    public function role(CharacterImageRole $role): static
    {
        return $this->state(fn (array $attributes): array => ['role' => $role]);
    }

    public function approved(): static
    {
        return $this->state(fn (array $attributes): array => ['approved' => true]);
    }
}
