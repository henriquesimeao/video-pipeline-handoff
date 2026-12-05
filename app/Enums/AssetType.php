<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Type of a file produced for a video.
 */
enum AssetType: string
{
    case Audio = 'audio';
    case Alignment = 'alignment';
    case Lipsync = 'lipsync';
    case Visual = 'visual';
    case Caption = 'caption';
    case Thumbnail = 'thumbnail';
    case Music = 'music';
    case Render = 'render';

    /**
     * Label shown in the Filament panel (pt_BR).
     */
    public function label(): string
    {
        return match ($this) {
            self::Audio => 'Áudio',
            self::Alignment => 'Alinhamento',
            self::Lipsync => 'Lip-sync',
            self::Visual => 'Visual',
            self::Caption => 'Legenda',
            self::Thumbnail => 'Thumbnail',
            self::Music => 'Trilha musical',
            self::Render => 'Vídeo renderizado',
        };
    }
}
