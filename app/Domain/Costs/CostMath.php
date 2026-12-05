<?php

declare(strict_types=1);

namespace App\Domain\Costs;

use InvalidArgumentException;

/**
 * Money and unit arithmetic with BCMath strings (never floats). Units and USD amounts are kept with
 * {@see self::SCALE} decimals, rounded half-up (half away from zero), like the `decimal(…, 4)` columns.
 */
final class CostMath
{
    public const int SCALE = 4;

    /** Largest value of a `decimal(14,4)` units column (`cost_ledger.units`). */
    public const string MAX_UNITS = '9999999999.9999';

    /**
     * Largest value of a `decimal(10,4)` money column (`cost_ledger.cost_usd`, `budget_approvals.estimated_total_usd`
     * and `approved_limit_usd`, `pipeline_steps.estimated_cost_usd`).
     */
    public const string MAX_USD = '999999.9999';

    /** Decimals kept in intermediate results before the final rounding; enough for exact half-up rounding. */
    private const int WORK_SCALE = 24;

    /**
     * Validates a non-negative decimal amount (`"12.5"`, `"0.165000"`, `12345`) and returns it rounded half-up to
     * {@see self::SCALE} decimals, e.g. `"12.5000"`.
     *
     * @throws InvalidArgumentException when the value is not a non-negative decimal number
     */
    public static function amount(string|int $value, string $name = 'amount'): string
    {
        $value = (string) $value;

        if (preg_match('/^[0-9]{1,20}(\.[0-9]{1,20})?$/', $value) !== 1) {
            throw new InvalidArgumentException(sprintf('%s must be a non-negative decimal number, got "%s".', $name, $value));
        }

        return self::round($value);
    }

    /**
     * {@see self::amount()} that also fits a `decimal(14,4)` units column ({@see self::MAX_UNITS}).
     *
     * @throws InvalidArgumentException when the value is not a non-negative decimal or is too large
     */
    public static function units(string|int $value, string $name = 'units'): string
    {
        return self::atMost(self::amount($value, $name), self::MAX_UNITS, $name);
    }

    /**
     * {@see self::amount()} that also fits a `decimal(10,4)` money column ({@see self::MAX_USD}).
     *
     * @throws InvalidArgumentException when the value is not a non-negative decimal or is too large
     */
    public static function usd(string|int $value, string $name = 'amount'): string
    {
        return self::atMost(self::amount($value, $name), self::MAX_USD, $name);
    }

    /**
     * Returns `$amount` (already normalized) when it is not above `$max`.
     *
     * @throws InvalidArgumentException when `$amount` is above `$max`
     */
    public static function atMost(string $amount, string $max, string $name): string
    {
        if (self::compare($amount, $max) > 0) {
            throw new InvalidArgumentException(sprintf(
                '%s must be at most %s to fit its database column, got "%s".',
                $name,
                $max,
                $amount,
            ));
        }

        return $amount;
    }

    /**
     * Cost of `$units` base units at `$unitPriceUsd` per `$scale` base units, rounded half-up to 4 decimals.
     * E.g. 12 345 chars at 0.165000 per 1k chars → `"2.0369"`.
     */
    public static function cost(string $units, string $unitPriceUsd, int $scale): string
    {
        $exact = bcdiv(bcmul($units, $unitPriceUsd, self::WORK_SCALE), (string) $scale, self::WORK_SCALE);

        return self::round($exact);
    }

    /**
     * Sum of amounts, with 4 decimals.
     */
    public static function add(string ...$amounts): string
    {
        $total = '0';

        foreach ($amounts as $amount) {
            $total = bcadd($total, $amount, self::WORK_SCALE);
        }

        return self::round($total);
    }

    /**
     * -1, 0 or 1, comparing at 4 decimals.
     */
    public static function compare(string $left, string $right): int
    {
        return bccomp($left, $right, self::SCALE);
    }

    private static function round(string $value): string
    {
        return bcadd(bcround($value, self::SCALE), '0', self::SCALE);
    }
}
