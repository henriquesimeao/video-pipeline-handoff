<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * Keeps RefreshDatabase away from real databases.
 *
 * Tests may only wipe a database whose name ends in `_testing` or `_testing_<suffix>`
 * (e.g. `video_pipeline_testing`, `video_pipeline_testing_t02`), and never with a cached
 * configuration, because a cached config ignores the environment set by phpunit.xml.
 */
final class TestDatabaseGuard
{
    public const string ALLOWED_NAME_PATTERN = '/_testing(_[a-z0-9]+)?$/';

    public static function isTestingDatabase(?string $databaseName): bool
    {
        return $databaseName !== null && preg_match(self::ALLOWED_NAME_PATTERN, $databaseName) === 1;
    }

    /**
     * @throws RuntimeException when the configuration is cached or the database is not a test database
     */
    public static function ensureSafe(?string $databaseName, bool $configurationIsCached): void
    {
        if ($configurationIsCached) {
            throw new RuntimeException(
                'Refusing to refresh the database: the configuration is cached, so phpunit.xml is ignored. '
                .'Run `php artisan config:clear` before the tests.',
            );
        }

        if (! self::isTestingDatabase($databaseName)) {
            throw new RuntimeException(sprintf(
                'Refusing to refresh database "%s": tests only run on databases matching %s '
                .'(e.g. video_pipeline_testing or video_pipeline_testing_t02).',
                $databaseName ?? '',
                self::ALLOWED_NAME_PATTERN,
            ));
        }
    }
}
