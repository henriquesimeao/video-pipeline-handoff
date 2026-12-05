<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Display label of a related record that may be soft-deleted: "Name" or "Name (excluído)".
 */
final class TrashedLabel
{
    public static function for(?Model $record, string $attribute): ?string
    {
        if ($record === null) {
            return null;
        }

        $label = (string) $record->getAttribute($attribute);

        return method_exists($record, 'trashed') && $record->trashed() === true
            ? "{$label} (excluído)"
            : $label;
    }
}
