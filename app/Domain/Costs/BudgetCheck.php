<?php

declare(strict_types=1);

namespace App\Domain\Costs;

/**
 * Result of {@see VideoBudget::check()} and {@see VideoBudget::checkStep()}. Amounts in USD as decimal strings with
 * 4 decimals. `pendingEstimateUsd` is the sum of the estimates of the video's `pending`, `paused` and `running` steps
 * (without the checked step, for `checkStep()`); `projectedTotalUsd` = spent + pending + the added estimate.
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
