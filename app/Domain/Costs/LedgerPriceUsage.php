<?php

declare(strict_types=1);

namespace App\Domain\Costs;

use App\Models\CostLedger;
use App\Models\ProviderPrice;

/**
 * A price is in use once any `cost_ledger` row references it (decision 40); from then on it can never be deleted.
 */
final class LedgerPriceUsage implements PriceUsage
{
    public function isInUse(ProviderPrice $price): bool
    {
        return CostLedger::query()->where('provider_price_id', $price->getKey())->exists();
    }
}
