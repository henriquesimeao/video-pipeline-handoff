<?php

declare(strict_types=1);

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentTimezone;

it('shows the Filament login page', function (): void {
    $this->get('/admin/login')
        ->assertOk()
        ->assertSee('Video Pipeline');
});

it('renders the panel in Portuguese', function (): void {
    expect(app()->getLocale())->toBe('pt_BR');

    $this->get('/admin/login')
        ->assertOk()
        ->assertSee('lang="pt-BR"', escape: false)
        ->assertSee('Faça login')
        ->assertSee('Senha');
});

it('redirects guests from the panel to the login page', function (): void {
    $this->get('/admin')->assertRedirect('/admin/login');
});

it('lets an authenticated user into the panel', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/admin')
        ->assertOk();
});

it('displays dates in America/Sao_Paulo in the panel', function (): void {
    $this->actingAs(User::factory()->create())->get('/admin')->assertOk();

    expect(Filament::getCurrentPanel()?->getId())->toBe('admin')
        ->and(FilamentTimezone::get())->toBe('America/Sao_Paulo');
});

it('has no public registration', function (): void {
    expect(Filament::getPanel('admin')->hasRegistration())->toBeFalse();

    $this->get('/admin/register')->assertNotFound();
});
