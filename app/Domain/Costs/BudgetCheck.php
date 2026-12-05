<?php

declare(strict_types=1);

namespace App\Domain\Costs;

/**
 * Result of {@see VideoBudget::check()}. Amounts in USD as decimal strings with 4 decimals.
 */
final readonly class BudgetCheck
{
    public const string LIMIT_FROM_CHANNEL = 'channel';

    public const string LIMIT_FROM_APPROVAL = 'approval';

    /**
     * @param  self::LIMIT_FROM_*  $limitSource  `channel` (channel budget for the video kind) or `approval` (latest approval)
     */
    public function __construct(
        public bool $allowed,
        public string $spentUsd,
        public string $pendingEstimateUsd,
        public string $projectedTotalUsd,
        public string $limitUsd,
        public string $limitSource,
    ) {}
}
