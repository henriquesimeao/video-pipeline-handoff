<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * No user is seeded: the single panel user is created with `php artisan make:filament-user`.
 */
final class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            TemplateSeeder::class,
            ProviderPriceSeeder::class,
            DemoSeeder::class,
        ]);
    }
}
