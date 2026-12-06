<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CharacterKind;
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
     * A `reference` character (decision 100) with expressions E1, E2 and G1, without images (so not ready).
     *
     * @param  list<array{code: string, description: string}>|null  $expressions
     */
    public function reference(?array $expressions = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'kind' => CharacterKind::Reference,
            'sprite_disk' => null,
            'sprite_path' => null,
            'poses' => null,
            'expressions' => $expressions ?? [
                ['code' => 'E1', 'description' => 'Atento, olhando o objeto de perto'],
                ['code' => 'E2', 'description' => 'Sobrancelha levantada, meio sorriso'],
                ['code' => 'G1', 'description' => 'Aponta com o indicador para uma peça'],
            ],
            'prompt_suffix' => 'Same character, same workshop. No text, no logos.',
        ]);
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
