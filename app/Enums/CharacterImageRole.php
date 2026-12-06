<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Role of a reference image of a character (decision 100). A `reference` character is ready only with an approved
 * `sheet` and an approved `set`; portraits are optional.
 */
enum CharacterImageRole: string
{
    case Sheet = 'sheet';
    case Set = 'set';
    case PortraitSquare = 'portrait_square';
    case PortraitWide = 'portrait_wide';

    /**
     * Label shown in the Filament panel (pt_BR).
     */
    public function label(): string
    {
        return match ($this) {
            self::Sheet => 'Folha de personagem',
            self::Set => 'Cenário',
            self::PortraitSquare => 'Retrato 1:1',
            self::PortraitWide => 'Retrato 16:9',
        };
    }

    /**
     * Whether a `reference` character needs an approved image of this role to be ready.
     */
    public function isRequired(): bool
    {
        return $this === self::Sheet || $this === self::Set;
    }

    /**
     * @return array<string, string> value => pt_BR label
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $role) {
            $options[$role->value] = $role->label();
        }

        return $options;
    }
}
