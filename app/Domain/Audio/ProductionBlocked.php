<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use RuntimeException;

/**
 * «Produzir» refused: the revision cannot be produced now. The message lists the pt_BR reasons.
 */
final class ProductionBlocked extends RuntimeException
{
    /**
     * @param  list<string>  $reasons
     */
    public function __construct(public readonly array $reasons)
    {
        parent::__construct(implode(' ', $reasons));
    }
}
