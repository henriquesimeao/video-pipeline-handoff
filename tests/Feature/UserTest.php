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
    $idsInCreationOrder = User::factory()->count(10)->create()->modelKeys();

    $sortedIds = $idsInCreationOrder;
    sort($sortedIds, SORT_STRING);

    expect($sortedIds)->toBe($idsInCreationOrder)
        ->and(User::query()->orderBy('id')->pluck('id')->all())->toBe($idsInCreationOrder)
        ->and(array_map(fn (string $id): string => $id[14], $idsInCreationOrder))->each->toBe('7');
});
