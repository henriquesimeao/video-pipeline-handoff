<?php

declare(strict_types=1);

use App\Domain\Scripts\ImportIssue;
use App\Domain\Scripts\ImportResult;
use App\Domain\Scripts\ScriptImporter;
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

// Image tests use a fixed thinking estimate and no thinking level, independent of the tuned production values (decisions 88, 94).
pest()->beforeEach(function (): void {
    config()->set('pipeline.visuals.estimated_thought_tokens', 900);
    config()->set('pipeline.visuals.thinking_level', null);
})->in('Feature/Visuals');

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

/**
 * Runs the script importer (T04) on a JSON text.
 */
function importScript(string $json): ImportResult
{
    return app(ScriptImporter::class)->import($json);
}

/**
 * Codes of the errors (or warnings) of an import result, in order.
 *
 * @return list<string>
 */
function issueCodes(ImportResult $result, string $kind = 'errors'): array
{
    $issues = $kind === 'warnings' ? $result->warnings : $result->errors;

    return array_map(static fn (ImportIssue $issue): string => $issue->code, $issues);
}
