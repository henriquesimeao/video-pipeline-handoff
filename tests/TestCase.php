<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\TestDatabaseGuard;

/**
 * Base class of every Feature test.
 *
 * RefreshDatabase is used here, not in Pest.php or in test files: a trait applied to a
 * subclass would replace this class's beforeRefreshingDatabase() and drop the guard.
 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /**
     * Called by RefreshDatabase before it migrates or wipes anything.
     */
    protected function beforeRefreshingDatabase(): void
    {
        $connection = config('database.default');
        $databaseName = is_string($connection) ? config("database.connections.{$connection}.database") : null;

        TestDatabaseGuard::ensureSafe(
            is_string($databaseName) ? $databaseName : null,
            $this->app->configurationIsCached(),
        );
    }
}
