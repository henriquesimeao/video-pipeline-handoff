<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ScriptFormat;
use App\Models\Channel;
use App\Models\Script;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Script>
 */
final class ScriptFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'channel_id' => Channel::factory(),
            'title' => fake()->sentence(6),
            'format' => ScriptFormat::Long,
            'current_revision' => 1,
        ];
    }
}
