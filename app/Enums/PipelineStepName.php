<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Step of the production pipeline of a video.
 */
enum PipelineStepName: string
{
    case Import = 'import';
    case Audio = 'audio';
    case Alignment = 'alignment';
    case Lipsync = 'lipsync';
    case Visual = 'visual';
    case Captions = 'captions';
    case Thumbnail = 'thumbnail';
    case Seo = 'seo';
    case Music = 'music';
    case Render = 'render';
    /** Render of the same video with the other engine, for the side-by-side comparison (decision 102). */
    case RenderCompare = 'render_compare';
    case Shorts = 'shorts';
    case Review = 'review';
    case Upload = 'upload';

    /**
     * Label shown in the Filament panel (pt_BR).
     */
    public function label(): string
    {
        return match ($this) {
            self::Import => 'Importação',
            self::Audio => 'Áudio',
            self::Alignment => 'Alinhamento',
            self::Lipsync => 'Lip-sync',
            self::Visual => 'Visuais',
            self::Captions => 'Legendas',
            self::Thumbnail => 'Thumbnail',
            self::Seo => 'SEO',
            self::Music => 'Trilha musical',
            self::Render => 'Renderização',
            self::RenderCompare => 'Renderização (comparação)',
            self::Shorts => 'Shorts',
            self::Review => 'Revisão',
            self::Upload => 'Upload',
        };
    }
}
