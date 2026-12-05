<?php

declare(strict_types=1);

use Tests\Support\TestDatabaseGuard;

it('accepts only test database names', function (?string $databaseName, bool $expected): void {
    expect(TestDatabaseGuard::isTestingDatabase($databaseName))->toBe($expected);
})->with([
    'main testing database' => ['video_pipeline_testing', true],
    'worktree testing database' => ['video_pipeline_testing_t02', true],
    'worktree with longer suffix' => ['video_pipeline_testing_t01b', true],
    'development database' => ['video_pipeline', false],
    'worktree development database' => ['video_pipeline_t02', false],
    'testing in the middle' => ['video_pipeline_testing_backup_x', false],
    'uppercase suffix' => ['video_pipeline_testing_T02', false],
    'trailing underscore' => ['video_pipeline_testing_', false],
    'testing as a prefix' => ['testing_video_pipeline', false],
    'no underscore before testing' => ['videotesting', false],
    'empty name' => ['', false],
    'missing name' => [null, false],
]);

it('lets a test database through when the config is not cached', function (): void {
    TestDatabaseGuard::ensureSafe('video_pipeline_testing_t02', configurationIsCached: false);

    expect(true)->toBeTrue();
});

it('refuses a non-test database', function (): void {
    TestDatabaseGuard::ensureSafe('video_pipeline', configurationIsCached: false);
})->throws(RuntimeException::class, 'Refusing to refresh database "video_pipeline"');

it('refuses to run with a cached configuration, even on a test database', function (): void {
    TestDatabaseGuard::ensureSafe('video_pipeline_testing', configurationIsCached: true);
})->throws(RuntimeException::class, 'configuration is cached');
