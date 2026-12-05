<?php

declare(strict_types=1);

use App\Exceptions\ImmutableRecordException;
use App\Models\ProviderPrice;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

it('refuses to update a price', function (): void {
    $price = ProviderPrice::factory()->create(['unit_price_usd' => '4.000000']);

    expect(fn () => $price->update(['unit_price_usd' => '5.000000']))
        ->toThrow(ImmutableRecordException::class)
        ->and($price->fresh()?->unit_price_usd)->toBe('4.000000');
});

it('rejects a duplicate provider, sku and valid_from', function (): void {
    $attributes = ['provider' => 'anthropic', 'sku' => 'claude-opus-5-5-input', 'valid_from' => '2026-12-05'];
    ProviderPrice::factory()->create($attributes);

    expect(fn () => ProviderPrice::factory()->create($attributes))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('casts the unit price to six decimals and valid_from to a date', function (): void {
    $price = ProviderPrice::factory()->create([
        'unit_price_usd' => '0.165',
        'valid_from' => '2026-12-05',
    ])->refresh();

    expect($price->unit_price_usd)->toBe('0.165000')
        ->and($price->valid_from)->toBeInstanceOf(Carbon::class)
        ->and($price->valid_from?->toDateString())->toBe('2026-12-05');
});

describe('currentFor', function (): void {
    beforeEach(function (): void {
        foreach (['2026-01-01' => '1.000000', '2026-06-01' => '2.000000', '2026-12-01' => '3.000000'] as $date => $value) {
            ProviderPrice::factory()->create([
                'provider' => 'anthropic',
                'sku' => 'claude-opus-5-5-output',
                'valid_from' => $date,
                'unit_price_usd' => $value,
            ]);
        }

        // Same sku at another provider and another sku at the same provider: must never be picked.
        ProviderPrice::factory()->create([
            'provider' => 'google', 'sku' => 'claude-opus-5-5-output', 'valid_from' => '2026-11-01', 'unit_price_usd' => '9.000000',
        ]);
        ProviderPrice::factory()->create([
            'provider' => 'anthropic', 'sku' => 'claude-opus-5-5-input', 'valid_from' => '2026-11-01', 'unit_price_usd' => '8.000000',
        ]);
    });

    it('picks the row with the greatest valid_from not after the date', function (string $at, string $expected): void {
        $price = ProviderPrice::currentFor('anthropic', 'claude-opus-5-5-output', Carbon::parse($at));

        expect($price?->unit_price_usd)->toBe($expected);
    })->with([
        'first day of the first price' => ['2026-01-01', '1.000000'],
        'between the first and second' => ['2026-05-31 23:59:59', '1.000000'],
        'first day of the second price' => ['2026-06-01 00:00:00', '2.000000'],
        'after the last price' => ['2027-03-10', '3.000000'],
    ]);

    it('returns null before the first price', function (): void {
        expect(ProviderPrice::currentFor('anthropic', 'claude-opus-5-5-output', Carbon::parse('2025-12-31')))->toBeNull();
    });

    it('returns null for an unknown sku', function (): void {
        expect(ProviderPrice::currentFor('anthropic', 'unknown-sku'))->toBeNull();
    });

    it('uses today when no date is given', function (): void {
        $this->travelTo(Carbon::parse('2026-07-15 12:00:00'));

        expect(ProviderPrice::currentFor('anthropic', 'claude-opus-5-5-output')?->unit_price_usd)->toBe('2.000000');
    });
});
