<?php

declare(strict_types=1);

namespace App\Domain\Costs;

use App\Enums\PipelineStepStatus;
use App\Enums\VideoKind;
use App\Models\BudgetApproval;
use App\Models\Channel;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\User;
use App\Models\Video;
use InvalidArgumentException;
use LogicException;

/**
 * Budget gate of a video (decisions 59 and 64): the projected total (real spend + estimates of the steps not paid
 * yet + the step about to run) must stay within the video's limit. The limit is the latest approval's, or else the
 * channel budget for the video kind. One approval per overrun: after approving, the gate only stops again above the
 * new limit.
 *
 * A step's estimate counts while it is `pending`, `paused` or `running` (a running step has no ledger row yet).
 * Callers must record the step's cost and set it `done` in one transaction, so each step is counted once: by its
 * estimate before, by its ledger row after.
 */
final class VideoBudget
{
    /** Statuses whose `estimated_cost_usd` counts in the projection (decision 64). */
    private const array PROJECTED_STATUSES = [
        PipelineStepStatus::Pending,
        PipelineStepStatus::Paused,
        PipelineStepStatus::Running,
    ];

    /**
     * Whole-video check:
     * - spent = sum of the video's `cost_ledger.cost_usd`;
     * - pending = sum of `estimated_cost_usd` of the video's `pending`, `paused` and `running` steps (null counts as 0);
     * - projected = spent + pending + `$additionalEstimateUsd`;
     * - limit = `approved_limit_usd` of the latest approval, else `budget_long_usd` / `budget_short_usd` by kind;
     * - allowed when projected ≤ limit.
     *
     * `$additionalEstimateUsd` is the estimate of work not stored in any step yet (`"0"` when there is none).
     * To check one of the video's steps, use {@see self::checkStep()}, which counts that step exactly once.
     *
     * @throws InvalidArgumentException when `$additionalEstimateUsd` is not a non-negative decimal
     */
    public function check(Video $video, string $additionalEstimateUsd): BudgetCheck
    {
        return $this->project($video, CostMath::amount($additionalEstimateUsd, 'additionalEstimateUsd'), null);
    }

    /**
     * Check before running `$step`: same as {@see self::check()}, but the step's stored estimate is left out of
     * pending and `$estimateUsd` is added instead, so the step counts exactly once whatever its status.
     *
     * @throws InvalidArgumentException when `$estimateUsd` is not a non-negative decimal
     */
    public function checkStep(PipelineStep $step, string $estimateUsd): BudgetCheck
    {
        $estimate = CostMath::amount($estimateUsd, 'estimateUsd');

        return $this->project(Video::query()->findOrFail($step->video_id), $estimate, $step);
    }

    /**
     * Records an approval raising the video's limit to `$newLimitUsd`. Stores the channel budget and the projected
     * total the limit is compared with: {@see self::checkStep()} with the step's stored estimate when `$step` is
     * given (the step that paused), else {@see self::check()} with nothing added. Does not resume anything.
     *
     * @throws InvalidArgumentException when the limit is below that projected total, is not a non-negative decimal
     *                                  or does not fit `decimal(10,4)`, or `$step` belongs to another video
     */
    public function approve(
        Video $video,
        string $newLimitUsd,
        User $by,
        ?PipelineStep $step = null,
        ?string $note = null,
    ): BudgetApproval {
        $limit = CostMath::usd($newLimitUsd, 'newLimitUsd');

        if ($step !== null && $step->video_id !== $video->getKey()) {
            throw new InvalidArgumentException('The pipeline step does not belong to the video.');
        }

        $projected = $step !== null
            ? $this->checkStep($step, (string) ($step->estimated_cost_usd ?? '0'))->projectedTotalUsd
            : $this->check($video, '0')->projectedTotalUsd;

        // projected ≤ limit ≤ MAX_USD, so estimated_total_usd fits its decimal(10,4) column too.
        if (CostMath::compare($limit, $projected) < 0) {
            throw new InvalidArgumentException(sprintf(
                'The approved limit (US$ %s) is below the projected total of the video (US$ %s).',
                $limit,
                $projected,
            ));
        }

        return BudgetApproval::query()->create([
            'video_id' => $video->getKey(),
            'pipeline_step_id' => $step?->getKey(),
            'budget_usd' => self::channelBudget($video, $video->resolveChannel()),
            'estimated_total_usd' => $projected,
            'approved_limit_usd' => $limit,
            'approved_by' => $by->getKey(),
            'approved_at' => now(),
            'note' => $note,
        ]);
    }

    /**
     * @param  string  $additional  normalized amount added to the projection
     * @param  PipelineStep|null  $excluded  step whose stored estimate is left out of pending
     */
    private function project(Video $video, string $additional, ?PipelineStep $excluded): BudgetCheck
    {
        $spent = CostMath::amount(self::decimalSum(
            CostLedger::query()->where('video_id', $video->getKey())->sum('cost_usd'),
        ));

        $steps = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->whereIn('status', self::PROJECTED_STATUSES);

        if ($excluded !== null) {
            $steps->whereKeyNot($excluded->getKey());
        }

        $pending = CostMath::amount(self::decimalSum($steps->sum('estimated_cost_usd')));

        $projected = CostMath::add($spent, $pending, $additional);

        $approval = $video->latestBudgetApproval()->first();

        [$limit, $source] = $approval instanceof BudgetApproval
            ? [CostMath::amount((string) $approval->approved_limit_usd), BudgetCheck::LIMIT_FROM_APPROVAL]
            : [CostMath::amount(self::channelBudget($video, $video->resolveChannel())), BudgetCheck::LIMIT_FROM_CHANNEL];

        return new BudgetCheck(
            allowed: CostMath::compare($projected, $limit) <= 0,
            spentUsd: $spent,
            pendingEstimateUsd: $pending,
            projectedTotalUsd: $projected,
            limitUsd: $limit,
            limitSource: $source,
        );
    }

    private static function channelBudget(Video $video, Channel $channel): string
    {
        return (string) ($video->kind === VideoKind::Short ? $channel->budget_short_usd : $channel->budget_long_usd);
    }

    /**
     * MySQL returns the SUM of a decimal column as a decimal string; the query builder returns 0 when there are no
     * rows. A float would mean precision was already lost, so it is refused.
     */
    private static function decimalSum(mixed $sum): string
    {
        return match (true) {
            $sum === null, $sum === '', $sum === 0 => '0',
            is_string($sum) => $sum,
            default => throw new LogicException('Unexpected SUM result type: '.get_debug_type($sum).'.'),
        };
    }
}
