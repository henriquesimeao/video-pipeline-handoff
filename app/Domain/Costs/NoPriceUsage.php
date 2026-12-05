<?php

declare(strict_types=1);

namespace App\Domain\Costs;

use App\Models\ProviderPrice;

/**
 * Phase 1 implementation: nothing records costs yet, so no price is in use.
 * Phase 2 replaces it with a check against `cost_ledger`.
 */
final class NoPriceUsage implements PriceUsage
{
    public function isInUse(ProviderPrice $price): bool
    {
        return false;
    }
}
