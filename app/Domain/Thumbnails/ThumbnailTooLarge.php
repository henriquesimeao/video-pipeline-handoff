<?php

declare(strict_types=1);

namespace App\Domain\Thumbnails;

/**
 * Even as JPEG quality 80 the composed thumbnail is above YouTube's 2 MB limit (the message is pt_BR, for the step).
 */
final class ThumbnailTooLarge extends InvalidThumbnail {}
