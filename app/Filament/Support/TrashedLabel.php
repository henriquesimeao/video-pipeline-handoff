<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Display label of a related record that may be soft-deleted: "Name" or "Name (excluído)".
 */
final class TrashedLabel
{
    public const string SUFFIX = ' (excluído)';

    public static function for(?Model $record, string $attribute): ?string
    {
        if ($record === null) {
            return null;
        }

        return self::suffix($record, (string) $record->getAttribute($attribute));
    }

    /**
     * Appends " (excluído)" to `$label` when `$record` is soft-deleted.
     */
    public static function suffix(Model $record, string $label): string
    {
        return self::isTrashed($record) ? $label.self::SUFFIX : $label;
    }

    public static function isTrashed(?Model $record): bool
    {
        return $record !== null && method_exists($record, 'trashed') && $record->trashed() === true;
    }
}
