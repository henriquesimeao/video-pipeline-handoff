<?php

declare(strict_types=1);

namespace App\Domain\Music;

/**
 * The background track of a video, as planned before «Produzir» (decisions 74 and 80): `reused` when a video of the
 * same channel already has a track with the same input hash (no call, no credits, estimate `"0.0000"`).
 * `estimatedCostUsd` is null when there is no usable `music-credit` price.
 */
final readonly class MusicPlan
{
    public function __construct(
        public int $lengthMs,
        public int $credits,
        public bool $reused,
        public ?string $estimatedCostUsd,
    ) {}
}
