<?php

declare(strict_types=1);

namespace App\Domain\Costs;

/**
 * Result of {@see QuotaGate::check()}, in provider units (e.g. ElevenLabs credits).
 *
 * `available` = units left in the cycle (limit + approved extra − used, never negative);
 * `shortfall` = units missing for the request (0 when allowed).
 */
final readonly class QuotaCheck
{
    public function __construct(
        public bool $allowed,
        public int $used,
        public int $limit,
        public int $approvedExtra,
        public int $available,
        public int $shortfall,
    ) {}
}
