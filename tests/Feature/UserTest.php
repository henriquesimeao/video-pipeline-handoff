<?php

declare(strict_types=1);

use App\Models\User;

it('gives users a lowercase UUID v7 primary key', function (): void {
    $user = User::factory()->create();

    expect($user->getKey())->toBeString()->toBeUuidV7()
        ->and($user->getKeyType())->toBe('string')
        ->and($user->getIncrementing())->toBeFalse()
        ->and(User::query()->whereKey($user->getKey())->exists())->toBeTrue();
});

it('generates time-ordered ids', function (): void {
    $first = User::factory()->create();
    $this->travel(1)->seconds();
    $second = User::factory()->create();

    expect(strcmp($first->getKey(), $second->getKey()))->toBeLessThan(0);
});
