<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Layout of a thumbnail option (decision 99): the same art and text composed three ways by the `thumbnail` template.
 */
enum ThumbnailLayout: string
{
    case Left = 'left';
    case Bottom = 'bottom';
    case Center = 'center';

    /**
     * Label shown in the Filament panel (pt_BR).
     */
    public function label(): string
    {
        return match ($this) {
            self::Left => 'Texto à esquerda',
            self::Bottom => 'Faixa inferior',
            self::Center => 'Centralizado',
        };
    }
}
