<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ProviderPrice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProviderPrice>
 */
final class ProviderPriceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'provider' => fake()->randomElement(['elevenlabs', 'anthropic', 'google']),
            'sku' => fake()->unique()->slug(2),
            'unit_type' => fake()->randomElement(['1k chars', '1M tokens', 'second']),
            'unit_price_usd' => sprintf('%d.%06d', fake()->numberBetween(0, 99), fake()->numberBetween(0, 999999)),
            'valid_from' => fake()->dateTimeBetween('-1 year')->format('Y-m-d'),
        ];
    }
}
