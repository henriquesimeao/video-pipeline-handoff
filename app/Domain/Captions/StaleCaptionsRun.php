<?php

declare(strict_types=1);

namespace App\Domain\Captions;

use RuntimeException;

/**
 * A captions run was overtaken by a newer one of the same video (the step's run token changed): its result is
 * discarded, the newer run owns the `captions` step and the caption assets.
 */
final class StaleCaptionsRun extends RuntimeException
{
    public static function forStep(string $stepId, int $runToken, int $currentToken): self
    {
        return new self("Captions run {$runToken} of step {$stepId} is stale: run {$currentToken} started after it.");
    }
}
