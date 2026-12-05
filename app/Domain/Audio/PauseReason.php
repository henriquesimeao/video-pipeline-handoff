<?php

declare(strict_types=1);

namespace App\Domain\Audio;

/**
 * Why a paid step (`audio`, `visual` or `music`) is `paused` (decisions 59 and 60). The reason is the start of the
 * step's `error` text, so the panel knows which approval resumes it: a new video limit, or extra ElevenLabs credits
 * for the cycle. Images pause only for the budget.
 */
enum PauseReason: string
{
    case Budget = 'budget';
    case Quota = 'quota';

    /**
     * Fixed start of the pt_BR message stored in `pipeline_steps.error`.
     */
    public function prefix(): string
    {
        return match ($this) {
            self::Budget => 'Orçamento do vídeo:',
            self::Quota => 'Cota de créditos da ElevenLabs:',
        };
    }

    public static function of(?string $error): ?self
    {
        foreach (self::cases() as $reason) {
            if ($error !== null && str_starts_with($error, $reason->prefix())) {
                return $reason;
            }
        }

        return null;
    }
}
