<?php

declare(strict_types=1);

namespace App\Domain\Costs;

use InvalidArgumentException;

/**
 * Unit of a provider price (`provider_prices.unit_type`): the base unit costs are counted in, and how many base
 * units one price unit covers. `"1k chars"` → `chars` × 1 000; `"1M tokens"` → `tokens` × 1 000 000;
 * `"second"` → `second` × 1.
 *
 * Accepted forms: `<n><k|M>? <base>` (n a positive integer up to 9 digits, `k` = ×1 000, `M` = ×1 000 000)
 * and `<base>`, where base is lowercase letters (words joined by `_`).
 */
final readonly class UnitType
{
    private const string PATTERN = '/^(?:(?<count>[1-9][0-9]{0,8})(?<multiplier>[kM])? +)?(?<base>[a-z]+(?:_[a-z]+)*)$/';

    /**
     * @param  positive-int  $scale
     */
    private function __construct(
        public string $base,
        public int $scale,
    ) {}

    /**
     * @throws InvalidArgumentException when the unit type is not in an accepted form
     */
    public static function parse(string $priceUnitType): self
    {
        if (preg_match(self::PATTERN, trim($priceUnitType), $matches) !== 1) {
            throw new InvalidArgumentException(sprintf('Unsupported price unit type "%s".', $priceUnitType));
        }

        $count = $matches['count'] === '' ? 1 : (int) $matches['count'];
        $multiplier = match ($matches['multiplier']) {
            'k' => 1_000,
            'M' => 1_000_000,
            default => 1,
        };
        $scale = $count * $multiplier;
        assert($scale >= 1);

        return new self($matches['base'], $scale);
    }
}
