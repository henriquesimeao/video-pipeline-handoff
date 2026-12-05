<?php

declare(strict_types=1);

namespace App\Domain\Costs;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Quota of a provider account in the current billing cycle, as reported by the provider
 * (ElevenLabs `GET /v1/user/subscription`: `character_count`, `character_limit`, `next_character_count_reset_unix`).
 * `resetsAt` identifies the cycle.
 */
final readonly class ProviderQuota
{
    /**
     * @throws InvalidArgumentException when `used` or `limit` is negative
     */
    public function __construct(
        public string $provider,
        public int $used,
        public int $limit,
        public CarbonImmutable $resetsAt,
    ) {
        if ($used < 0 || $limit < 0) {
            throw new InvalidArgumentException('Quota used and limit must not be negative.');
        }
    }

    /**
     * The cycle key stored in `provider_quota_approvals.cycle_resets_at`: `resetsAt` in UTC, at second precision.
     */
    public function cycleResetsAtUtc(): CarbonImmutable
    {
        return $this->resetsAt->utc()->startOfSecond();
    }
}
