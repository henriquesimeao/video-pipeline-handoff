<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Animations\Claude\AnthropicClient;
use App\Domain\Animations\Claude\SdkAnthropicClient;
use App\Domain\Costs\LedgerPriceUsage;
use App\Domain\Costs\PriceUsage;
use App\Domain\Render\HyperFramesRenderer;
use App\Domain\Render\Renderer;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * @var array<class-string, class-string>
     */
    public array $bindings = [
        PriceUsage::class => LedgerPriceUsage::class,
        // The default adapter (decision 70); the render jobs pick the adapter per engine with RendererFactory.
        Renderer::class => HyperFramesRenderer::class,
        // Claude for the animation pilot (decision 110); tests bind a fake.
        AnthropicClient::class => SdkAnthropicClient::class,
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
