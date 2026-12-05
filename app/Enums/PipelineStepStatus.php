<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Status of a pipeline step.
 */
enum PipelineStepStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
    case Paused = 'paused';

    /**
     * Label shown in the Filament panel (pt_BR).
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pendente',
            self::Running => 'Em execução',
            self::Done => 'Concluída',
            self::Failed => 'Falhou',
            self::Paused => 'Pausada',
        };
    }
}
