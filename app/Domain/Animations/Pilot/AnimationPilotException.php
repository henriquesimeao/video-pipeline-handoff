<?php

declare(strict_types=1);

namespace App\Domain\Animations\Pilot;

use RuntimeException;

/**
 * The pilot cannot run for this video/scene (pt_BR message, printed by the command). Raised before any paid call.
 */
final class AnimationPilotException extends RuntimeException {}
