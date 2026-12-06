<?php

declare(strict_types=1);

namespace App\Domain\Thumbnails;

use RuntimeException;

/**
 * A composed thumbnail that cannot be used (the message is pt_BR and safe to store in the step's `error`).
 */
class InvalidThumbnail extends RuntimeException {}
