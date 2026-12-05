<?php

declare(strict_types=1);

namespace App\Domain\Audio;

/**
 * One scene of a script revision, as the audio step needs it. `index` is the 0-based position in `scenes[]`.
 * `section` is `''` when the payload has none (missing or null), so audio and captions compare the same values.
 */
final readonly class ScriptScene
{
    public function __construct(
        public int $index,
        public string $sceneId,
        public string $section,
        public string $narration,
        public ?string $delivery,
    ) {}
}
