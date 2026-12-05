<?php

declare(strict_types=1);

namespace App\Filament\Forms;

use App\Rules\JsonObject;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\CodeEditor\Enums\Language;
use Illuminate\Database\Eloquent\Model;

/**
 * JSON column edited as validated JSON text.
 *
 * The model `array` casts turn `{}` into `[]`, so the editor is filled from the raw database value and saves the
 * text decoded as objects (not associative arrays): `{}` survives an edit and is stored as `{}`.
 */
final class JsonEditor
{
    public const int TEXT_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public static function make(string $column, string $default = '{}'): CodeEditor
    {
        return CodeEditor::make($column)
            ->language(Language::Json)
            ->default($default)
            ->required()
            ->rule(new JsonObject)
            ->formatStateUsing(static fn (?Model $record, mixed $state): mixed => $record?->exists
                ? self::toText($record->getRawOriginal($column))
                : $state)
            ->dehydrateStateUsing(static fn (mixed $state): mixed => self::toValue($state));
    }

    /**
     * Raw JSON from the database as pretty-printed text.
     */
    public static function toText(mixed $rawJson): ?string
    {
        if (! is_string($rawJson) || ! json_validate($rawJson)) {
            return null;
        }

        $text = json_encode(json_decode($rawJson), self::TEXT_FLAGS);

        return $text === false ? null : $text;
    }

    /**
     * Validated JSON text decoded with objects kept as objects, ready for the model's JSON cast.
     */
    public static function toValue(mixed $text): mixed
    {
        return is_string($text) ? json_decode($text) : null;
    }
}
