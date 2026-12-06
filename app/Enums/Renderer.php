<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Video renderer. The channel sets the default; a script may override it per video (decision 7).
 */
enum Renderer: string
{
    case HyperFrames = 'hyperframes';
    case Remotion = 'remotion';

    /**
     * Label shown in the Filament panel (pt_BR).
     */
    public function label(): string
    {
        return match ($this) {
            self::HyperFrames => 'HyperFrames',
            self::Remotion => 'Remotion',
        };
    }

    /**
     * The other engine: the one a side-by-side comparison renders with (decision 102).
     */
    public function other(): self
    {
        return match ($this) {
            self::HyperFrames => self::Remotion,
            self::Remotion => self::HyperFrames,
        };
    }
}
