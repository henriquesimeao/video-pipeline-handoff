<?php

declare(strict_types=1);

use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Feature tests run on Tests\TestCase against the MySQL testing database,
| refreshed for every test. TestCase already uses RefreshDatabase together with
| the test database guard: do not add RefreshDatabase here or in test files,
| it would replace the guard.
|
*/

pest()->extend(TestCase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
*/

expect()->extend('toBeUuidV7', fn () => $this->toMatch(
    '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
));

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * Sorts object keys recursively (lists keep their order). MySQL JSON columns do not keep the key order
 * of the stored document, so compare decoded JSON columns through this.
 *
 * @param  array<array-key, mixed>  $value
 * @return array<array-key, mixed>
 */
function sortKeysRecursively(array $value): array
{
    if (! array_is_list($value)) {
        ksort($value);
    }

    return array_map(fn (mixed $item): mixed => is_array($item) ? sortKeysRecursively($item) : $item, $value);
}

expect()->extend('toBeJsonEquivalentTo', function (array $expected) {
    expect($this->value)->toBeArray();
    expect(sortKeysRecursively($this->value))->toBe(sortKeysRecursively($expected));

    return $this;
});
