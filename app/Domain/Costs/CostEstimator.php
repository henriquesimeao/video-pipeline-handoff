<?php

declare(strict_types=1);

namespace App\Domain\Costs;

use App\Exceptions\MissingPriceException;
use App\Models\ProviderPrice;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Estimates the cost of an operation with the price in force, without writing anything (used before a step).
 * Same math as {@see CostRecorder}.
 */
final class CostEstimator
{
    /**
     * Cost in USD (4 decimals) of `$units` base units of the price's unit (e.g. chars for a `1k chars` price).
     *
     * `$expectedBase` (e.g. `chars`) is the base unit the caller counted `$units` in; when given, a price with
     * another base is refused instead of silently pricing the wrong unit.
     *
     * @throws MissingPriceException when no price is in force at `$at` (default: now)
     * @throws InvalidArgumentException when the units or the price's unit type are invalid, or the base differs
     */
    public function estimate(
        string $provider,
        string $sku,
        string|int $units,
        ?CarbonInterface $at = null,
        ?string $expectedBase = null,
    ): string {
        $units = CostMath::amount($units, 'units');
        $price = $this->priceFor($provider, $sku, $at);
        $this->assertBase($price, $expectedBase);

        return $this->costFor($price, $units);
    }

    /**
     * Price in force for provider + sku at `$at` (default: now; see {@see ProviderPrice::currentFor()}).
     *
     * @throws MissingPriceException
     */
    public function priceFor(string $provider, string $sku, ?CarbonInterface $at = null): ProviderPrice
    {
        return ProviderPrice::currentFor($provider, $sku, $at)
            ?? throw new MissingPriceException($provider, $sku, $at);
    }

    /**
     * Cost in USD of `$units` (already normalized with {@see CostMath::amount()}) base units at `$price`:
     * `units × unit_price / scale`, rounded half-up to 4 decimals.
     *
     * @throws InvalidArgumentException when the price's unit type is invalid
     */
    public function costFor(ProviderPrice $price, string $units): string
    {
        return CostMath::cost($units, (string) $price->unit_price_usd, UnitType::parse($price->unit_type)->scale);
    }

    /**
     * Refuses a price whose base unit is not `$expectedBase` (no check when it is null).
     *
     * @throws InvalidArgumentException when the price's unit type is invalid or its base differs
     */
    public function assertBase(ProviderPrice $price, ?string $expectedBase): void
    {
        if ($expectedBase === null) {
            return;
        }

        $base = UnitType::parse($price->unit_type)->base;

        if ($base !== $expectedBase) {
            throw new InvalidArgumentException(sprintf(
                'The price in force for provider "%s", sku "%s" is per "%s" (%s), but the units were counted in "%s".',
                $price->provider,
                $price->sku,
                $base,
                $price->unit_type,
                $expectedBase,
            ));
        }
    }
}
