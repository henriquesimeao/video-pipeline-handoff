<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * File format of an animation of the library (decision 107): plain Lottie JSON, or dotLottie (a zip with a manifest
 * and the animation JSON). The value is the one stored in `animations.format`; {@see extension()} is the extension of
 * the stored file and of the scene's media file.
 */
enum AnimationFormat: string
{
    case Json = 'json';
    case Lottie = 'lottie';

    /**
     * Label shown in the Filament panel (pt_BR).
     */
    public function label(): string
    {
        return match ($this) {
            self::Json => 'Lottie JSON',
            self::Lottie => 'dotLottie',
        };
    }

    /**
     * Extension of the stored file (`animations/<id>.json` or `animations/<id>.lottie`).
     */
    public function extension(): string
    {
        return $this->value;
    }

    /**
     * Content type of a download of the file.
     */
    public function mimeType(): string
    {
        return match ($this) {
            self::Json => 'application/json',
            self::Lottie => 'application/zip',
        };
    }
}
