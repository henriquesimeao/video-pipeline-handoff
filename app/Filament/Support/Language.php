<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Forms\Components\TextInput;

/**
 * BCP 47 language tag as used by voices and channels (e.g. `en-US`, `pt-BR`, `es`).
 */
final class Language
{
    public const string PATTERN = '/^[a-z]{2,3}(-[A-Z]{2})?$/';

    public static function input(string $column = 'language'): TextInput
    {
        return TextInput::make($column)
            ->label('Idioma')
            ->helperText('Código BCP 47, ex.: en-US, pt-BR.')
            ->placeholder('en-US')
            ->required()
            ->maxLength(255)
            ->regex(self::PATTERN)
            ->validationMessages([
                'regex' => 'Use um código de idioma BCP 47, ex.: en-US ou pt-BR.',
            ]);
    }
}
