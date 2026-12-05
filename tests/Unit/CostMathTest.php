<?php

declare(strict_types=1);

use App\Domain\Costs\CostMath;
use App\Domain\Costs\UnitType;

describe('UnitType::parse', function (): void {
    it('parses the base unit and the scale', function (string $unitType, string $base, int $scale): void {
        $parsed = UnitType::parse($unitType);

        expect($parsed->base)->toBe($base)
            ->and($parsed->scale)->toBe($scale);
    })->with([
        '1k chars' => ['1k chars', 'chars', 1_000],
        '1M tokens' => ['1M tokens', 'tokens', 1_000_000],
        'second' => ['second', 'second', 1],
        'plain count' => ['1000 chars', 'chars', 1_000],
        'count with k' => ['2k chars', 'chars', 2_000],
        'count with M' => ['10M tokens', 'tokens', 10_000_000],
        'one unit' => ['1 image', 'image', 1],
        'underscored base' => ['1k output_tokens', 'output_tokens', 1_000],
        'surrounding spaces' => ['  1k chars ', 'chars', 1_000],
    ]);

    it('rejects anything else', function (string $unitType): void {
        expect(fn () => UnitType::parse($unitType))->toThrow(InvalidArgumentException::class);
    })->with([
        'empty' => [''],
        'multiplier without count' => ['k chars'],
        'zero count' => ['0k chars'],
        'leading zero' => ['01k chars'],
        'lowercase m' => ['1m tokens'],
        'uppercase K' => ['1K chars'],
        'no space' => ['1kchars'],
        'decimal count' => ['1.5k chars'],
        'negative' => ['-1k chars'],
        'uppercase base' => ['1k Chars'],
        'two words' => ['1k output tokens'],
        'per sign' => ['chars/1k'],
        'count only' => ['1000'],
        'too many digits' => ['1234567890 chars'],
    ]);
});

describe('CostMath', function (): void {
    it('computes the task example: 12 345 chars at 0.165000 per 1k chars', function (): void {
        expect(CostMath::cost('12345.0000', '0.165000', 1_000))->toBe('2.0369');
    });

    it('rounds half-up to 4 decimals', function (string $units, string $price, int $scale, string $expected): void {
        expect(CostMath::cost($units, $price, $scale))->toBe($expected);
    })->with([
        'exactly half rounds up' => ['1', '0.00005', 1, '0.0001'],
        'just below half rounds down' => ['1', '0.000049', 1, '0.0000'],
        'half at the 5th decimal after division' => ['5', '0.1', 10_000, '0.0001'],
        'below half after division' => ['4', '0.1', 10_000, '0.0000'],
        'non-terminating division' => ['1', '1', 3, '0.3333'],
        'non-terminating, rounds up' => ['2', '1', 3, '0.6667'],
        'zero units' => ['0', '4.000000', 1_000_000, '0.0000'],
        'tokens' => ['1500000', '20.000000', 1_000_000, '30.0000'],
        'seconds' => ['8.5', '0.050000', 1, '0.4250'],
    ]);

    it('keeps exact values float math would lose', function (): void {
        // 0.1 + 0.2 style trap: 3 × 0.1 per unit.
        expect(CostMath::cost('3', '0.100000', 1))->toBe('0.3000')
            ->and(CostMath::add('0.1000', '0.2000'))->toBe('0.3000')
            // 99 999 999.9999 × 0.099999999 = 9 999 999.89999000001 → rounds up at the 4th decimal.
            ->and(CostMath::cost('99999999.9999', '99.999999', 1_000))->toBe('9999999.9000');
    });

    it('normalizes amounts to 4 decimals with half-up rounding', function (string|int $value, string $expected): void {
        expect(CostMath::amount($value))->toBe($expected);
    })->with([
        'integer' => [12345, '12345.0000'],
        'integer string' => ['20', '20.0000'],
        'two decimals' => ['20.00', '20.0000'],
        'six decimals, rounds up' => ['0.123450', '0.1235'],
        'six decimals, rounds down' => ['0.123449', '0.1234'],
        'zero' => ['0', '0.0000'],
    ]);

    it('rejects amounts that are not non-negative decimals', function (string $value): void {
        expect(fn () => CostMath::amount($value, 'units'))->toThrow(InvalidArgumentException::class, 'units');
    })->with([
        'negative' => ['-1'],
        'empty' => [''],
        'text' => ['abc'],
        'exponent' => ['1e3'],
        'comma' => ['1,5'],
        'trailing dot' => ['1.'],
        'leading dot' => ['.5'],
        'spaces' => [' 1'],
        'plus sign' => ['+1'],
    ]);

    it('adds and compares at 4 decimals', function (): void {
        expect(CostMath::add())->toBe('0.0000')
            ->and(CostMath::add('1.0000', '2.5000', '0.0001'))->toBe('3.5001')
            ->and(CostMath::compare('1.0000', '1.0000'))->toBe(0)
            ->and(CostMath::compare('1.0001', '1.0000'))->toBe(1)
            ->and(CostMath::compare('0.9999', '1.0000'))->toBe(-1);
    });
});

describe('CostMath column ranges', function (): void {
    it('accepts units up to decimal(14,4) and USD up to decimal(10,4)', function (): void {
        expect(CostMath::units('9999999999.9999'))->toBe('9999999999.9999')
            ->and(CostMath::units(0))->toBe('0.0000')
            ->and(CostMath::usd('999999.9999'))->toBe('999999.9999')
            ->and(CostMath::usd('20'))->toBe('20.0000');
    });

    it('refuses values above the column maximum, after rounding', function (Closure $call, string $message): void {
        expect($call)->toThrow(InvalidArgumentException::class, $message);
    })->with([
        'units, 11 digits' => [fn () => CostMath::units('10000000000'), 'units must be at most 9999999999.9999'],
        'units, rounding' => [fn () => CostMath::units('9999999999.99995'), '9999999999.9999'],
        'usd, 7 digits' => [fn () => CostMath::usd('1000000', 'limit'), 'limit must be at most 999999.9999'],
        'usd, rounding' => [fn () => CostMath::usd('999999.99995'), '999999.9999'],
        'usd, still validates format' => [fn () => CostMath::usd('-1', 'limit'), 'non-negative'],
    ]);
});
