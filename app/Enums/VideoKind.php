<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Kind of video produced from a script revision: the long video or one of its Shorts.
 */
enum VideoKind: string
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
