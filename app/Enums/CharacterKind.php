<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How a channel character is made (decision 100): layered sprites animated with Rhubarb, or approved reference
 * images (character sheet + set, optional portraits) with a markdown bible.
 */
enum CharacterKind: string
{
    case Sprites = 'sprites';
    case Reference = 'reference';

    /**
     * Label shown in the Filament panel (pt_BR).
     */
    public function label(): string
    {
        return match ($this) {
            self::Sprites => 'Sprites (camadas + Rhubarb)',
            self::Reference => 'Referências (folha + cenário)',
        };
    }
}
