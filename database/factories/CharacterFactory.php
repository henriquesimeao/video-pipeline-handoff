<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Character;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Character>
 */
final class CharacterFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->firstName();

        return [
            'name' => $name,
            'bible' => fake()->paragraph(),
            'sprite_disk' => 'local',
            'sprite_path' => 'characters/'.Str::slug($name),
            'poses' => [
                'poses' => ['neutral', 'pointing', 'explaining', 'thinking', 'waving'],
                'mouths' => Character::RHUBARB_MOUTHS,
            ],
        ];
    }

    /**
     * @param  list<string>  $poses
     */
    public function withPoses(array $poses): static
    {
        return $this->state(fn (array $attributes): array => [
            'poses' => [
                'poses' => $poses,
                'mouths' => Character::RHUBARB_MOUTHS,
            ],
        ]);
    }
}
