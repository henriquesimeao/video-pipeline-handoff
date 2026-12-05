<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use RuntimeException;

/**
 * Another attempt of the same step is calling ElevenLabs now (`running`, started less than
 * {@see SceneAudioGenerator::staleRunningSeconds()} ago). The job releases itself until that attempt is stale and then
 * takes over (T09b M1); it never ends silently.
 */
final class StepInFlight extends RuntimeException
{
    public function __construct(public readonly string $stepId, public readonly int $secondsUntilStale)
    {
        parent::__construct(sprintf('Audio step %s is running in another attempt; stale in %d s.', $stepId, $secondsUntilStale));
    }
}
