<?php

declare(strict_types=1);

namespace App\Domain\Audio;

/**
 * Paths (disk `local`) and checksums of a scene's freshly written audio and alignment files.
 */
final readonly class WrittenSceneAudio
{
    public function __construct(
        public string $audioPath,
        public string $alignmentPath,
        public string $audioChecksum,
        public string $alignmentChecksum,
        public int $durationMs,
        public bool $hasAlignment,
    ) {}
}
