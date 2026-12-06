<?php

declare(strict_types=1);

namespace App\Domain\Characters;

use App\Domain\Render\MediaProbe;

/**
 * A clip copied into the staging folder of the `local` disk and probed by the render service, ready to be recorded
 * ({@see CharacterClips::recordStaged()}).
 */
final readonly class StagedClip
{
    public function __construct(
        public string $stagedPath,
        public string $extension,
        public string $sha256,
        public int $bytes,
        public MediaProbe $probe,
    ) {}
}
