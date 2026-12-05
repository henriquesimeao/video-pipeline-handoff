<?php

declare(strict_types=1);

use Tests\TestCase;

it('runs the test database guard before RefreshDatabase', function (): void {
    $hook = new ReflectionMethod($this, 'beforeRefreshingDatabase');

    expect($hook->getDeclaringClass()->getName())->toBe(TestCase::class);
});

it('stops RefreshDatabase when the default connection points to a non-test database', function (): void {
    $connection = config('database.default');
    $original = config("database.connections.{$connection}.database");

    config()->set("database.connections.{$connection}.database", 'video_pipeline');

    try {
        expect(fn () => $this->beforeRefreshingDatabase())
            ->toThrow(RuntimeException::class, 'Refusing to refresh database "video_pipeline"');
    } finally {
        config()->set("database.connections.{$connection}.database", $original);
    }
});
