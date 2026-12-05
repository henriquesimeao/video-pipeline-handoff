<?php

declare(strict_types=1);

namespace App\Filament\Resources\Scripts\Support;

use App\Domain\Scripts\ImportIssue;
use App\Models\ScriptRevision;
use Carbon\CarbonInterface;

/**
 * Typed reads of the cast attributes of a {@see ScriptRevision} (the model declares casts, not `@property` types).
 */
final class RevisionAttributes
{
    /**
     * Columns the scripts list and the revisions table read: never `payload`, which can be large.
     */
    public const array LIST_COLUMNS = ['id', 'script_id', 'revision', 'schema_version', 'imported_at', 'warnings', 'checksum'];

    /**
     * {@see LIST_COLUMNS} qualified with the table name (the `latestOfMany` query joins the table with itself).
     *
     * @return list<string>
     */
    public static function listColumns(): array
    {
        $table = (new ScriptRevision)->getTable();

        return array_map(static fn (string $column): string => "{$table}.{$column}", self::LIST_COLUMNS);
    }

    /**
     * @return array<array-key, mixed>
     */
    public static function payload(ScriptRevision $revision): array
    {
        $payload = $revision->getAttribute('payload');

        return is_array($payload) ? $payload : [];
    }

    /**
     * Stored import warnings (decision 35), each shaped like {@see ImportIssue::toArray()}.
     *
     * @return list<array<string, mixed>>
     */
    public static function warnings(ScriptRevision $revision): array
    {
        $warnings = $revision->getAttribute('warnings');

        /** @var list<array<string, mixed>> */
        return is_array($warnings) ? array_values(array_filter($warnings, is_array(...))) : [];
    }

    public static function importedAt(ScriptRevision $revision): ?CarbonInterface
    {
        $importedAt = $revision->getAttribute('imported_at');

        return $importedAt instanceof CarbonInterface ? $importedAt : null;
    }
}
