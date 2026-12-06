<?php

declare(strict_types=1);

namespace App\Domain\Animations\Pilot;

use RuntimeException;

/**
 * Ends a pilot run without another call: the cause is not the page (missing key, HTTP or connection error, refusal,
 * the renderer unreachable, the cost not recorded). Internal to {@see AnimationPilot}.
 */
final class PilotStopped extends RuntimeException {}
