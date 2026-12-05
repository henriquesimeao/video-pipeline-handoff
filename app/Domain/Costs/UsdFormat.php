<?php

declare(strict_types=1);

namespace App\Domain\Costs;

/**
 * pt_BR display of USD decimal strings and credit counts, without floats: `"1234.5"` → `"US$ 1.234,50"`.
 */
final class UsdFormat
{
    /**
     * @param  int<0, 4>  $decimals
     */
    public static function usd(string $amount, int $decimals = 2): string
    {
        return 'US$ '.self::number($amount, $decimals);
    }

    /**
     * @param  int<0, 4>  $decimals
     */
    public static function number(string $amount, int $decimals = 2): string
    {
        $rounded = bcround(CostMath::amount($amount), $decimals);
        [$integer, $fraction] = array_pad(explode('.', bcadd($rounded, '0', $decimals)), 2, '');

        $grouped = strrev(implode('.', str_split(strrev($integer), 3)));

        return $decimals === 0 ? $grouped : "{$grouped},{$fraction}";
    }

    public static function credits(int $credits): string
    {
        return number_format($credits, 0, ',', '.');
    }

    /**
     * Rounds a USD amount up to the cent (`"21.0001"` → `"21.01"`), e.g. to prefill an approval limit.
     */
    public static function ceilToCent(string $amount): string
    {
        return bcadd(bcdiv(bcceil(bcmul(CostMath::amount($amount), '100', 4)), '100', 2), '0', 2);
    }
}
