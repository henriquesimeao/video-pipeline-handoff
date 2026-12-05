<?php

declare(strict_types=1);

namespace App\Exceptions;

use Carbon\CarbonInterface;
use RuntimeException;

/**
 * No provider price is in force for a provider + sku at the given moment: the cost cannot be estimated or recorded.
 * The fix is to register the price in the panel (Cadastros → Preços).
 */
final class MissingPriceException extends RuntimeException
{
    public function __construct(
        public readonly string $provider,
        public readonly string $sku,
        public readonly ?CarbonInterface $at = null,
    ) {
        parent::__construct(sprintf(
            'No price in force for provider "%s", sku "%s"%s.',
            $provider,
            $sku,
            $at === null ? '' : ' at '.$at->toIso8601String(),
        ));
    }
}
