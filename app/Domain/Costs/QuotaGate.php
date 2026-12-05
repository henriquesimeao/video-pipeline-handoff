<?php

declare(strict_types=1);

namespace App\Domain\Costs;

use App\Models\ProviderQuotaApproval;
use App\Models\User;
use InvalidArgumentException;

/**
 * Provider quota gate (decision 60): an operation that would pass the plan's quota in the current cycle stops and
 * asks for approval. An approval adds extra units for that cycle only (matched by `cycle_resets_at` at second
 * precision), valid for every video; approvals of other cycles are ignored and approvals of the same cycle add up.
 */
final class QuotaGate
{
    /** Largest value of the unsigned int column `provider_quota_approvals.extra_units`. */
    public const int MAX_EXTRA_UNITS = 4_294_967_295;

    /**
     * Allowed when `used + unitsNeeded ≤ limit + approved extra` of the quota's cycle.
     *
     * @throws InvalidArgumentException when `$unitsNeeded` is negative
     */
    public function check(ProviderQuota $quota, int $unitsNeeded): QuotaCheck
    {
        if ($unitsNeeded < 0) {
            throw new InvalidArgumentException('Units needed must not be negative.');
        }

        $approvedExtra = $this->approvedExtra($quota);
        $capacity = $quota->limit + $approvedExtra;
        $shortfall = max(0, $quota->used + $unitsNeeded - $capacity);

        return new QuotaCheck(
            allowed: $shortfall === 0,
            used: $quota->used,
            limit: $quota->limit,
            approvedExtra: $approvedExtra,
            available: max(0, $capacity - $quota->used),
            shortfall: $shortfall,
        );
    }

    /**
     * Records `$extraUnits` extra units for the quota's cycle.
     *
     * @throws InvalidArgumentException when `$extraUnits` is not positive or does not fit the unsigned int column
     */
    public function approve(ProviderQuota $quota, int $extraUnits, User $by, ?string $note = null): ProviderQuotaApproval
    {
        if ($extraUnits < 1) {
            throw new InvalidArgumentException('Extra units must be positive.');
        }

        if ($extraUnits > self::MAX_EXTRA_UNITS) {
            throw new InvalidArgumentException(sprintf(
                'Extra units must be at most %d to fit provider_quota_approvals.extra_units, got %d.',
                self::MAX_EXTRA_UNITS,
                $extraUnits,
            ));
        }

        return ProviderQuotaApproval::query()->create([
            'provider' => $quota->provider,
            'cycle_resets_at' => $quota->cycleResetsAtUtc(),
            'extra_units' => $extraUnits,
            'approved_by' => $by->getKey(),
            'approved_at' => now(),
            'note' => $note,
        ]);
    }

    private function approvedExtra(ProviderQuota $quota): int
    {
        $sum = ProviderQuotaApproval::query()
            ->where('provider', $quota->provider)
            ->where('cycle_resets_at', $quota->cycleResetsAtUtc()->format('Y-m-d H:i:s'))
            ->sum('extra_units');

        return (int) $sum;
    }
}
