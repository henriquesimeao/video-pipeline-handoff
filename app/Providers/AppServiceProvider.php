<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Costs\LedgerPriceUsage;
use App\Domain\Costs\PriceUsage;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * @var array<class-string, class-string>
     */
    public array $bindings = [
        PriceUsage::class => LedgerPriceUsage::class,
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
