<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Production status of a video.
 */
enum VideoStatus: string
{
    case Draft = 'draft';
    case Producing = 'producing';
    case Review = 'review';
    case Approved = 'approved';
    case Published = 'published';
    case Failed = 'failed';
    case PausedBudget = 'paused_budget';

    /**
     * Label shown in the Filament panel (pt_BR).
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Rascunho',
            self::Producing => 'Em produção',
            self::Review => 'Em revisão',
            self::Approved => 'Aprovado',
            self::Published => 'Publicado',
            self::Failed => 'Falhou',
            self::PausedBudget => 'Pausado (orçamento)',
        };
    }
}
