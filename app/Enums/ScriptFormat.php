<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Script format, as in the contract's `format` field.
 */
enum ScriptFormat: string
{
    case Long = 'long';
    case Short = 'short';

    /**
     * Label shown in the Filament panel (pt_BR).
     */
    public function label(): string
    {
        return match ($this) {
            self::Long => 'Longo',
            self::Short => 'Short',
        };
    }
}
