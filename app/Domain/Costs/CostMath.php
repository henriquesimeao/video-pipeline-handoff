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
