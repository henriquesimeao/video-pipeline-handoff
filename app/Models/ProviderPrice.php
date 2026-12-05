<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Costs\PriceUsage;
use App\Exceptions\ImmutableRecordException;
use Carbon\CarbonInterface;
use Database\Factories\ProviderPriceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Unit price of a paid provider operation, valid from `valid_from` until the next row of the same provider + sku.
 * Immutable once created: to change a price, create a new row with a new `valid_from`.
 */
#[Fillable([
    'provider',
    'sku',
    'unit_type',
    'unit_price_usd',
    'valid_from',
])]
final class ProviderPrice extends Model
{
    /** @use HasFactory<ProviderPriceFactory> */
    use HasFactory, HasUuids;

    /**
     * Price in force on `$at` (default: today, UTC): the row with the greatest `valid_from` not after that date.
     */
    public static function currentFor(string $provider, string $sku, ?CarbonInterface $at = null): ?self
    {
        $at ??= now();

        return self::query()
            ->where('provider', $provider)
            ->where('sku', $sku)
            ->where('valid_from', '<=', $at->toDateString())
            ->orderByDesc('valid_from')
            ->first();
    }

    /**
     * Whether recorded costs already reference this price (decision 40). A price in use can no longer be deleted.
     */
    public function isInUse(): bool
    {
        return app(PriceUsage::class)->isInUse($this);
    }

    protected static function booted(): void
    {
        self::updating(static function (self $price): never {
            throw ImmutableRecordException::cannotUpdate($price);
        });

        // Unused prices may be deleted (e.g. a typo); once a cost references a price it is kept forever (decision 40).
        self::deleting(static function (self $price): void {
            if ($price->isInUse()) {
                throw ImmutableRecordException::cannotDelete($price);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_price_usd' => 'decimal:6',
            'valid_from' => 'date',
        ];
    }
}
