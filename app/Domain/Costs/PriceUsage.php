<?php

declare(strict_types=1);

namespace App\Domain\Costs;

use App\Models\ProviderPrice;

/**
 * Tells whether a provider price is already referenced by recorded costs (decision 40).
 * A price in use is immutable forever and can no longer be deleted.
 */
interface PriceUsage
{
    public function isInUse(ProviderPrice $price): bool;
}
