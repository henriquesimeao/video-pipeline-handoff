<?php

declare(strict_types=1);

namespace App\Domain\Animations\Pilot;

use RuntimeException;
use Throwable;

/**
 * An unexpected error inside {@see AnimationPilot::run()} (not a page problem, not a known stop): the run so far
 * travels with it, so the command still exports `report.json` and prints the totals of the calls already paid, then
 * exits non-zero. `run->stopped` holds the error's class and message (the Anthropic key and the renderer token
 * removed); the original is the previous exception.
 */
final class PilotInterrupted extends RuntimeException
{
    public function __construct(public readonly PilotRun $run, Throwable $previous)
    {
        parent::__construct((string) $run->stopped, 0, $previous);
    }
}
