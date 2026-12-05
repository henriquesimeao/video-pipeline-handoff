<?php

declare(strict_types=1);

namespace App\Domain\Audio;

/**
 * Result of «Retomar» ({@see AudioProduction::resumeWithoutApproval()}): whether both gates pass now and the video was
 * resumed (no approval written), how many jobs were queued, and the pt_BR reasons when it was not.
 */
final readonly class ResumeAttempt
{
    /**
     * @param  list<string>  $reasons
     */
    public function __construct(
        public bool $resumed,
        public int $queued,
        public array $reasons,
    ) {}
}
