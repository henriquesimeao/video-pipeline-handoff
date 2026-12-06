<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Http\Controllers\AnimationMediaController;
use App\Http\Controllers\AssetMediaController;
use App\Http\Controllers\CharacterClipMediaController;
use App\Http\Controllers\CharacterImageMediaController;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

final class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName('Video Pipeline')
            // Single-user system: Filament login only, no registration or password reset.
            ->login()
            // The app and the database stay in UTC; the panel displays dates in São Paulo time (decision 30).
            ->bootUsing(function (): void {
                FilamentTimezone::set(config('app.display_timezone'));
            })
            ->colors([
                'primary' => Color::Amber,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            // Audio player of the video page (T09), character images (T17) and clips (T18a): only for the signed-in user.
            ->authenticatedRoutes(function (): void {
                Route::get('/media/assets/{asset}', AssetMediaController::class)->name('media.asset');
                Route::get('/media/character-images/{image}', CharacterImageMediaController::class)->name('media.character-image');
                Route::get('/media/character-clips/{clip}', CharacterClipMediaController::class)->name('media.character-clip');
                Route::get('/media/animations/{animation}', AnimationMediaController::class)->name('media.animation')->withTrashed();
            });
    }
}
