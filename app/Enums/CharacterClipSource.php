<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a clip of a character's bank came from (decision 104): uploaded by the owner (panel or
 * `pipeline:character-clips-import`), or generated with Gemini Omni.
 */
enum CharacterClipSource: string
{
    case Upload = 'upload';
    case Omni = 'omni';

    /**
     * Label shown in the Filament panel (pt_BR).
     */
    public function label(): string
    {
        return match ($this) {
            self::Upload => 'Enviado',
            self::Omni => 'Gerado (Omni)',
        };
    }
}
