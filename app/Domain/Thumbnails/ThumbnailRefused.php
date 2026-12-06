<?php

declare(strict_types=1);

namespace App\Domain\Thumbnails;

use InvalidArgumentException;

/**
 * A thumbnail action refused for a reason the owner can fix (empty or long text, option gone, no art). The message is
 * pt_BR, for a notification or a field error.
 */
final class ThumbnailRefused extends InvalidArgumentException {}
