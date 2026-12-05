<?php

declare(strict_types=1);

use App\Models\User;

it('blocks guests from the Horizon dashboard', function (): void {
    $this->get('/horizon')->assertForbidden();
});

it('blocks guests from Horizon even in the local environment', function (): void {
    app()->detectEnvironment(fn (): string => 'local');

    expect(app()->environment('local'))->toBeTrue();

    $this->get('/horizon')->assertForbidden();
});

it('lets an authenticated user open the Horizon dashboard', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/horizon')
        ->assertOk();
});
