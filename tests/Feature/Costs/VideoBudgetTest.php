<?php

declare(strict_types=1);

use App\Domain\Costs\BudgetCheck;
use App\Domain\Costs\VideoBudget;
use App\Enums\VideoStatus;
use App\Models\BudgetApproval;
use App\Models\Channel;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\User;
use App\Models\Video;

beforeEach(function (): void {
    $this->channel = Channel::factory()->create(['budget_long_usd' => '20.00', 'budget_short_usd' => '1.00']);
    $this->revision = ScriptRevision::factory()->for(Script::factory()->for($this->channel))->create();
    $this->video = Video::factory()->for($this->revision)->producing()->create();
    $this->user = User::factory()->create();
});

/**
 * Spent 5.0000 (two ledger rows), pending 6.0000 (pending 3 + paused 2 + running 1 + pending without estimate);
 * done and failed steps and other videos' rows do not count (decision 64).
 */
function seedBudgetHistory(Video $video): void
{
    CostLedger::factory()->forVideo($video)->cost('3.5000')->create();
    CostLedger::factory()->forVideo($video)->cost('1.5000')->create();

    PipelineStep::factory()->for($video)->audio('s001')->pending()->estimated('3.0000')->create();
    PipelineStep::factory()->for($video)->audio('s002')->paused()->estimated('2.0000')->create();
    PipelineStep::factory()->for($video)->audio('s003')->pending()->create(); // null estimate counts as 0
    PipelineStep::factory()->for($video)->audio('s004')->running()->estimated('1.0000')->create();
    PipelineStep::factory()->for($video)->audio('s005')->done()->estimated('100.0000')->create();
    PipelineStep::factory()->for($video)->audio('s006')->failed()->estimated('100.0000')->create();

    $other = Video::factory()->create();
    CostLedger::factory()->forVideo($other)->cost('100.0000')->create();
    PipelineStep::factory()->for($other)->pending()->estimated('100.0000')->create();
}

describe('check', function (): void {
    it('allows a projected total under the channel budget', function (): void {
        seedBudgetHistory($this->video);

        $check = app(VideoBudget::class)->check($this->video, '4.25');

        expect($check)->toBeInstanceOf(BudgetCheck::class)
            ->and($check->allowed)->toBeTrue()
            ->and($check->spentUsd)->toBe('5.0000')
            ->and($check->pendingEstimateUsd)->toBe('6.0000')
            ->and($check->projectedTotalUsd)->toBe('15.2500')
            ->and($check->limitUsd)->toBe('20.0000')
            ->and($check->limitSource)->toBe(BudgetCheck::LIMIT_FROM_CHANNEL)
            ->and($check->limitSource)->toBe('channel');
    });

    it('counts running steps and leaves done and failed steps out', function (): void {
        PipelineStep::factory()->for($this->video)->audio('s001')->running()->estimated('7.0000')->create();
        PipelineStep::factory()->for($this->video)->audio('s002')->failed()->estimated('50.0000')->create();
        PipelineStep::factory()->for($this->video)->audio('s003')->done()->estimated('50.0000')->create();

        $check = app(VideoBudget::class)->check($this->video, '0');

        expect($check->pendingEstimateUsd)->toBe('7.0000')
            ->and($check->projectedTotalUsd)->toBe('7.0000');
    });

    it('allows a projected total equal to the limit', function (): void {
        seedBudgetHistory($this->video);

        $check = app(VideoBudget::class)->check($this->video, '9');

        expect($check->projectedTotalUsd)->toBe('20.0000')
            ->and($check->allowed)->toBeTrue();
    });

    it('refuses a projected total over the limit', function (): void {
        seedBudgetHistory($this->video);

        $check = app(VideoBudget::class)->check($this->video, '9.0001');

        expect($check->projectedTotalUsd)->toBe('20.0001')
            ->and($check->allowed)->toBeFalse();
    });

    it('starts from zero for a new video', function (): void {
        $check = app(VideoBudget::class)->check($this->video, '0');

        expect($check->spentUsd)->toBe('0.0000')
            ->and($check->pendingEstimateUsd)->toBe('0.0000')
            ->and($check->projectedTotalUsd)->toBe('0.0000')
            ->and($check->allowed)->toBeTrue();
    });

    it('uses the short budget for a Short', function (): void {
        $short = Video::factory()->for($this->revision)->short('sh01')->create();
        CostLedger::factory()->forVideo($short)->cost('0.9000')->create();

        $budget = app(VideoBudget::class);

        expect($budget->check($short, '0.1')->allowed)->toBeTrue()
            ->and($budget->check($short, '0.1001')->allowed)->toBeFalse()
            ->and($budget->check($short, '0')->limitUsd)->toBe('1.0000');
    });

    it('uses the budget of a soft-deleted channel', function (): void {
        $this->channel->delete();

        expect(app(VideoBudget::class)->check($this->video, '0')->limitUsd)->toBe('20.0000');
    });

    it('refuses an invalid additional estimate', function (string $estimate): void {
        expect(fn () => app(VideoBudget::class)->check($this->video, $estimate))->toThrow(InvalidArgumentException::class);
    })->with(['negative' => ['-1'], 'text' => ['abc'], 'empty' => ['']]);

    it('uses the approved limit instead of the channel budget', function (): void {
        seedBudgetHistory($this->video);
        $budget = app(VideoBudget::class);

        expect($budget->check($this->video, '14')->allowed)->toBeFalse();

        $budget->approve($this->video, '30', $this->user);

        $check = $budget->check($this->video, '14');

        expect($check->allowed)->toBeTrue()
            ->and($check->limitUsd)->toBe('30.0000')
            ->and($check->limitSource)->toBe(BudgetCheck::LIMIT_FROM_APPROVAL)
            ->and($budget->check($this->video, '19.0001')->allowed)->toBeFalse();
    });

    it('uses the latest approval, even when its limit is lower', function (): void {
        BudgetApproval::factory()->for($this->video)->limit('40.0000')->create(['approved_at' => now()->subHour()]);
        BudgetApproval::factory()->for($this->video)->limit('25.0000')->create(['approved_at' => now()]);
        BudgetApproval::factory()->for($this->video)->limit('99.0000')->create(['approved_at' => now()->subDay()]);
        BudgetApproval::factory()->for(Video::factory())->limit('500.0000')->create(['approved_at' => now()->addHour()]);

        $check = app(VideoBudget::class)->check($this->video, '0');

        expect($check->limitUsd)->toBe('25.0000')
            ->and($check->limitSource)->toBe('approval');
    });

    it('breaks a tie in approved_at with the later (time-ordered) id', function (): void {
        $at = now()->startOfSecond();
        BudgetApproval::factory()->for($this->video)->limit('40.0000')->create(['approved_at' => $at]);
        BudgetApproval::factory()->for($this->video)->limit('35.0000')->create(['approved_at' => $at]);

        expect(app(VideoBudget::class)->check($this->video, '0')->limitUsd)->toBe('35.0000');
    });
});

describe('approve', function (): void {
    it('records the channel budget, the projected total, the limit and who approved', function (): void {
        seedBudgetHistory($this->video);
        $step = PipelineStep::factory()->for($this->video)->audio('s007')->paused()->estimated('12.0000')->create();
        $this->travelTo('2026-12-10 15:00:00');

        $approval = app(VideoBudget::class)
            ->approve($this->video, '25.5', $this->user, $step, 'Episódio especial')
            ->refresh();

        expect($approval->video_id)->toBe($this->video->getKey())
            ->and($approval->pipeline_step_id)->toBe($step->getKey())
            ->and($approval->budget_usd)->toBe('20.00')
            ->and($approval->estimated_total_usd)->toBe('23.0000') // 5 spent + 6 pending + 12 paused step, counted once
            ->and($approval->approved_limit_usd)->toBe('25.5000')
            ->and($approval->approved_by)->toBe($this->user->getKey())
            ->and($approval->approved_at?->toDateTimeString())->toBe('2026-12-10 15:00:00')
            ->and($approval->note)->toBe('Episódio especial');
    });

    it('records the short budget for a Short', function (): void {
        $short = Video::factory()->for($this->revision)->short('sh01')->create();

        expect(app(VideoBudget::class)->approve($short, '2', $this->user)->refresh()->budget_usd)->toBe('1.00');
    });

    it('keeps the budget of the moment when the channel budget changes later', function (): void {
        $approval = app(VideoBudget::class)->approve($this->video, '30', $this->user);

        $this->channel->update(['budget_long_usd' => '50.00']);

        expect($approval->refresh()->budget_usd)->toBe('20.00');
    });

    it('accepts a limit equal to the projected total', function (): void {
        seedBudgetHistory($this->video);

        expect(app(VideoBudget::class)->approve($this->video, '11.0000', $this->user)->refresh()->approved_limit_usd)
            ->toBe('11.0000');
    });

    it('refuses a limit below the projected total', function (): void {
        seedBudgetHistory($this->video);

        expect(fn () => app(VideoBudget::class)->approve($this->video, '10.9999', $this->user))
            ->toThrow(InvalidArgumentException::class, '11.0000');

        expect(BudgetApproval::query()->count())->toBe(0);
    });

    it('refuses a limit that does not fit decimal(10,4) before writing', function (string $limit): void {
        expect(fn () => app(VideoBudget::class)->approve($this->video, $limit, $this->user))
            ->toThrow(InvalidArgumentException::class, '999999.9999');

        expect(BudgetApproval::query()->count())->toBe(0);
    })->with([
        'seven integer digits' => ['1000000'],
        'rounds up past the maximum' => ['999999.99995'],
    ]);

    it('accepts the largest limit that fits', function (): void {
        expect(app(VideoBudget::class)->approve($this->video, '999999.9999', $this->user)->refresh()->approved_limit_usd)
            ->toBe('999999.9999');
    });

    it('refuses an invalid limit', function (): void {
        expect(fn () => app(VideoBudget::class)->approve($this->video, '-1', $this->user))
            ->toThrow(InvalidArgumentException::class);
    });

    it('refuses a step of another video', function (): void {
        $otherStep = PipelineStep::factory()->create();

        expect(fn () => app(VideoBudget::class)->approve($this->video, '30', $this->user, $otherStep))
            ->toThrow(InvalidArgumentException::class, 'step');

        expect(BudgetApproval::query()->count())->toBe(0);
    });

    it('does not resume anything', function (): void {
        $video = Video::factory()->for($this->revision)->pausedBudget()->create();
        $step = PipelineStep::factory()->for($video)->paused()->estimated('25.0000')->create();

        app(VideoBudget::class)->approve($video, '30', $this->user, $step);

        expect($video->refresh()->status)->toBe(VideoStatus::PausedBudget)
            ->and($step->refresh()->status->value)->toBe('paused');
    });
});

describe('checkStep (decision 64)', function (): void {
    it('counts the step once: spent 18 + paused step of 3, approved at 21, does not pause again', function (): void {
        CostLedger::factory()->forVideo($this->video)->cost('18.0000')->create();
        $step = PipelineStep::factory()->for($this->video)->audio('s010')->paused()->estimated('3.0000')->create();
        $budget = app(VideoBudget::class);

        $before = $budget->checkStep($step, '3.0000');

        expect($before->allowed)->toBeFalse() // 21 > 20 (channel budget)
            ->and($before->pendingEstimateUsd)->toBe('0.0000')
            ->and($before->projectedTotalUsd)->toBe('21.0000');

        $approval = $budget->approve($this->video, '21', $this->user, $step)->refresh();

        $after = $budget->checkStep($step, '3.0000');

        expect($approval->estimated_total_usd)->toBe('21.0000')
            ->and($after->allowed)->toBeTrue()
            ->and($after->projectedTotalUsd)->toBe('21.0000')
            ->and($after->limitSource)->toBe(BudgetCheck::LIMIT_FROM_APPROVAL)
            // The whole-video check plus the same estimate would count the paused step twice (18 + 3 + 3).
            ->and($budget->check($this->video, '3.0000')->projectedTotalUsd)->toBe('24.0000')
            ->and($budget->check($this->video, '3.0000')->allowed)->toBeFalse();
    });

    it('replaces the stored estimate with the given one, whatever the step status', function (string $status): void {
        CostLedger::factory()->forVideo($this->video)->cost('2.0000')->create();
        PipelineStep::factory()->for($this->video)->audio('s001')->pending()->estimated('1.0000')->create();
        PipelineStep::factory()->for($this->video)->audio('s002')->running()->estimated('0.5000')->create();
        $step = PipelineStep::factory()->for($this->video)->audio('s003')->state(['status' => $status])->estimated('4.0000')->create();

        $check = app(VideoBudget::class)->checkStep($step, '6.0000');

        expect($check->spentUsd)->toBe('2.0000')
            ->and($check->pendingEstimateUsd)->toBe('1.5000')
            ->and($check->projectedTotalUsd)->toBe('9.5000');
    })->with(['pending', 'paused', 'running', 'done', 'failed']);

    it('uses the video of the step, its kind and its latest approval', function (): void {
        $short = Video::factory()->for($this->revision)->short('sh01')->create();
        $step = PipelineStep::factory()->for($short)->audio('s001')->pending()->estimated('0.8000')->create();
        PipelineStep::factory()->for($this->video)->audio('s001')->pending()->estimated('50.0000')->create();

        $budget = app(VideoBudget::class);

        expect($budget->checkStep($step, '1.0000')->allowed)->toBeTrue()
            ->and($budget->checkStep($step, '1.0001')->allowed)->toBeFalse()
            ->and($budget->checkStep($step, '0')->limitUsd)->toBe('1.0000');

        $budget->approve($short, '2', $this->user, $step);

        expect($budget->checkStep($step, '2.0000')->allowed)->toBeTrue();
    });

    it('refuses an invalid estimate', function (string $estimate): void {
        $step = PipelineStep::factory()->for($this->video)->create();

        expect(fn () => app(VideoBudget::class)->checkStep($step, $estimate))->toThrow(InvalidArgumentException::class);
    })->with(['negative' => ['-1'], 'text' => ['abc'], 'empty' => ['']]);

    it('counts the stored estimate of the step given to approve exactly once', function (): void {
        seedBudgetHistory($this->video);
        $running = PipelineStep::query()->where('video_id', $this->video->getKey())->where('scene_key', 's004')->sole();

        // 5 spent + 6 pending (including the running step's 1) = 11, with the step counted once.
        expect(fn () => app(VideoBudget::class)->approve($this->video, '10.9999', $this->user, $running))
            ->toThrow(InvalidArgumentException::class, '11.0000');

        expect(app(VideoBudget::class)->approve($this->video, '11', $this->user, $running)->refresh()->estimated_total_usd)
            ->toBe('11.0000');
    });
});
