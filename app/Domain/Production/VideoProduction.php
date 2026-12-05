<?php

declare(strict_types=1);

namespace App\Domain\Production;

use App\Domain\Audio\ApprovalNotNeeded;
use App\Domain\Audio\AudioProduction;
use App\Domain\Audio\ElevenLabs\ElevenLabsAccount;
use App\Domain\Audio\PauseReason;
use App\Domain\Audio\ProductionBlocked;
use App\Domain\Audio\QuotaNeed;
use App\Domain\Audio\ResumeAttempt;
use App\Domain\Costs\BudgetCheck;
use App\Domain\Costs\QuotaGate;
use App\Domain\Costs\UsdFormat;
use App\Domain\Costs\VideoBudget;
use App\Domain\Music\MusicProduction;
use App\Domain\Visuals\ScenePlan as ImagePlan;
use App\Domain\Visuals\VisualProduction;
use App\Domain\Visuals\VisualScriptException;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoKind;
use App\Enums\VideoStatus;
use App\Models\BudgetApproval;
use App\Models\PipelineStep;
use App\Models\ProviderQuotaApproval;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\User;
use App\Models\Video;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A video's production across its parts, as driven from the panel (decisions 49, 59, 60, 69, 72, 74, 80):
 *
 * - «Produzir» ({@see start()}): checks every part first ({@see blockers()}: the voice and ElevenLabs checks of the
 *   audio, the images' plan and `GEMINI_API_KEY` when an image must be generated), then creates, in one transaction,
 *   the video, its `audio` steps (one per scene) and `captions` step, the `seo` step, the `music` step (when the
 *   script has `music`) and the `visual` steps (one per image scene). Jobs dispatched inside the transaction are
 *   pushed only after it commits (`after_commit` on the Redis queue connections), and the audio is dispatched after
 *   the commit: an exception leaves nothing half-created and no job runs for an uncommitted step;
 * - the pauses of every paid step type (`audio`, `visual`, `music`; {@see PauseReason}) and what resumes them:
 *   «Aprovar novo teto» ({@see approveBudget()}), «Liberar créditos extras» ({@see approveQuota()}) and «Retomar»
 *   ({@see resumeWithoutApproval()}). Resuming re-queues every paused step through its own service
 *   ({@see AudioProduction::resume()}, {@see VisualProduction::resume()}, {@see MusicProduction::resume()}), and each
 *   job checks its gates again.
 *
 * ElevenLabs credits: speech and music share the account's quota, so the credits in flight are those of both
 * ({@see ElevenLabsInFlight::total()}). Visual steps pause only for the budget.
 *
 * Approvals are serialised (per video for the budget, per provider for the quota) and checked again under the lock,
 * so a second submit writes nothing ({@see ApprovalNotNeeded}).
 */
final readonly class VideoProduction
{
    public const int APPROVAL_LOCK_SECONDS = 30;

    public const int APPROVAL_LOCK_WAIT_SECONDS = 10;

    /** Step types that can be paused by a gate, in the order they are listed and resumed. */
    private const array PAUSABLE_STEPS = [PipelineStepName::Audio, PipelineStepName::Visual, PipelineStepName::Music];

    public function __construct(
        private AudioProduction $audio,
        private VisualProduction $visuals,
        private MusicProduction $music,
        private ElevenLabsAccount $account,
        private VideoBudget $budget,
        private QuotaGate $quotaGate,
        private ElevenLabsInFlight $inFlight,
    ) {}

    public static function budgetApprovalLockKey(string $videoId): string
    {
        return "budget-approval:{$videoId}";
    }

    public static function quotaApprovalLockKey(string $provider): string
    {
        return "quota-approval:{$provider}";
    }

    /**
     * The video «Produzir» would create, unsaved (the long video, or the Short of a short script; no `short_key`).
     */
    public function draft(ScriptRevision $revision): Video
    {
        $script = Script::query()->findOrFail($revision->script_id);

        return new Video([
            'script_revision_id' => $revision->getKey(),
            'kind' => VideoKind::from($script->format->value),
            'short_key' => null,
            'status' => VideoStatus::Draft,
        ]);
    }

    /**
     * Why «Produzir» is not possible for the revision now (pt_BR); empty when it is. `$draft` is the video to plan
     * the images for (default: {@see draft()}).
     *
     * @return list<string>
     */
    public function blockers(ScriptRevision $revision, ?Video $draft = null): array
    {
        $reasons = $this->audio->blockers($revision);

        try {
            $images = $this->visuals->plan($draft ?? $this->draft($revision));
        } catch (VisualScriptException $exception) {
            return [...$reasons, $exception->getMessage()];
        }

        $toGenerate = array_filter($images, static fn (ImagePlan $plan): bool => ! $plan->reused);

        return $toGenerate === [] ? $reasons : [...$reasons, ...$this->visuals->blockers()];
    }

    /**
     * Numbers of the «Produzir» confirmation (reads the ElevenLabs account for the credits, memoised per request).
     */
    public function plan(ScriptRevision $revision, ?Video $draft = null): ProductionSummary
    {
        $draft ??= $this->draft($revision);
        $images = null;
        $problem = null;

        try {
            $images = $this->visuals->plan($draft);
        } catch (VisualScriptException $exception) {
            $problem = $exception->getMessage();
        }

        return new ProductionSummary(
            audio: $this->audio->plan($revision),
            images: $images,
            imagesProblem: $problem,
            music: $this->music->plan($draft),
        );
    }

    /**
     * «Produzir»: creates the video and the steps of every part in one transaction, then dispatches. Serialised per
     * revision: a second call while one runs (double click) is refused.
     *
     * @throws ProductionBlocked when {@see blockers()} is not empty, the images cannot be planned or another
     *                           «Produzir» of the revision is running (nothing is created)
     */
    public function start(ScriptRevision $revision): Video
    {
        $lock = Cache::lock(AudioProduction::produceLockKey((string) $revision->getKey()), AudioProduction::PRODUCE_LOCK_SECONDS);

        if (! $lock->get()) {
            throw ProductionBlocked::alreadyStarting();
        }

        try {
            return $this->startLocked($revision);
        } finally {
            $lock->release();
        }
    }

    private function startLocked(ScriptRevision $revision): Video
    {
        $blockers = $this->blockers($revision);
        if ($blockers !== []) {
            throw new ProductionBlocked($blockers);
        }

        $plan = $this->audio->plan($revision, withSubscription: false);

        try {
            $video = DB::transaction(function () use ($revision, $plan): Video {
                $video = $this->audio->createVideo($revision, $plan);

                PipelineStep::query()->create([
                    'video_id' => $video->getKey(),
                    'step' => PipelineStepName::Seo,
                    'scene_key' => null,
                    'status' => PipelineStepStatus::Pending,
                    'attempts' => 0,
                    'estimated_cost_usd' => null,
                ]);

                // Both create their steps and queue them; the push waits for the commit (`after_commit`).
                $this->music->start($video);
                $this->visuals->start($video);

                return $video;
            });
        } catch (VisualScriptException $exception) {
            throw new ProductionBlocked([$exception->getMessage()]);
        }

        $this->audio->dispatch($video);

        return $video->refresh();
    }

    /**
     * The video's paused `audio`, `visual` and `music` steps (only those paused for `$reason` when given), audio
     * first.
     *
     * @return list<PipelineStep>
     */
    public function pausedSteps(Video $video, ?PauseReason $reason = null): array
    {
        $steps = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->whereIn('step', self::PAUSABLE_STEPS)
            ->where('status', PipelineStepStatus::Paused)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->filter(static fn (PipelineStep $step): bool => $reason === null || PauseReason::of($step->error) === $reason)
            ->sortBy(static fn (PipelineStep $step): int|false => array_search($step->step, self::PAUSABLE_STEPS, true))
            ->values()
            ->all();

        return $steps;
    }

    /**
     * Whether some paid step of the video (audio, image or music) is paused (budget or quota).
     */
    public function isPaused(Video $video): bool
    {
        return $this->pausedSteps($video) !== [];
    }

    /**
     * Whether some paid step of the video is paused for `$reason`.
     */
    public function isPausedFor(Video $video, PauseReason $reason): bool
    {
        return $this->pausedSteps($video, $reason) !== [];
    }

    /**
     * Every paused step back to `pending` (the video back to `producing`) and queued again, each through its own
     * service; the jobs check their gates again.
     *
     * @return int number of jobs queued
     */
    public function resume(Video $video): int
    {
        return $this->audio->resume($video)
            + $this->visuals->resume($video)
            + ($this->music->resume($video) ? 1 : 0);
    }

    /**
     * «Retomar» (T09b M3, every step type): checks both gates again now and resumes the paused steps without writing
     * any approval when they pass (e.g. the channel budget was raised or the credits renewed). Otherwise nothing
     * changes and the reasons say which approval is still needed — or, when ElevenLabs gives no cycle date, that the
     * plan must be checked.
     */
    public function resumeWithoutApproval(Video $video): ResumeAttempt
    {
        $paused = $this->pausedSteps($video);

        if ($paused === []) {
            return new ResumeAttempt(false, 0, ['Nenhuma etapa deste vídeo está pausada.']);
        }

        $reasons = [];
        $budget = $this->budget->check($video, '0');

        if (! $budget->allowed) {
            $reasons[] = sprintf(
                'O orçamento ainda não cobre o previsto (%s; limite %s, %s): use «Aprovar novo teto».',
                UsdFormat::usd($budget->projectedTotalUsd, 4),
                UsdFormat::usd($budget->limitUsd, 2),
                $budget->limitSource === BudgetCheck::LIMIT_FROM_APPROVAL ? 'teto aprovado' : 'orçamento do canal',
            );
        }

        $credits = self::creditsOf($paused);

        if ($credits > 0) {
            $quotaReason = $this->quotaResumeReason($credits + $this->inFlight->total());

            if ($quotaReason !== null) {
                $reasons[] = $quotaReason;
            }
        }

        if ($reasons !== []) {
            return new ResumeAttempt(false, 0, $reasons);
        }

        return new ResumeAttempt(true, $this->resume($video), []);
    }

    /**
     * Limit prefilled in «Aprovar novo teto»: the projected total rounded up to the cent.
     */
    public function suggestedLimit(Video $video): string
    {
        return UsdFormat::ceilToCent($this->budget->check($video, '0')->projectedTotalUsd);
    }

    /**
     * «Aprovar novo teto» (decision 59): records the approval (linked to the first step paused for the budget, audio
     * first) and resumes every paused step of the video. Serialised per video and checked again under the lock.
     *
     * @throws InvalidArgumentException when the limit is below the projected total or out of range
     * @throws ApprovalNotNeeded when no step is paused for the budget any more (e.g. a second submit); nothing written
     * @throws LockTimeoutException when another approval of the video holds the lock for too long
     */
    public function approveBudget(Video $video, string $limitUsd, User $by, ?string $note = null): BudgetApproval
    {
        return Cache::lock(self::budgetApprovalLockKey((string) $video->getKey()), self::APPROVAL_LOCK_SECONDS)->block(
            self::APPROVAL_LOCK_WAIT_SECONDS,
            function () use ($video, $limitUsd, $by, $note): BudgetApproval {
                $pausedStep = $this->pausedSteps($video, PauseReason::Budget)[0] ?? null;

                if ($pausedStep === null) {
                    throw ApprovalNotNeeded::budget();
                }

                $approval = $this->budget->approve($video, $limitUsd, $by, $pausedStep, $note);
                $this->resume($video);

                return $approval;
            },
        );
    }

    /**
     * Credits the video needs from the account to resume (live reading, at most 30 s old): its audio and music steps
     * paused for the quota plus every ElevenLabs call in flight (speech and music).
     */
    public function quotaNeed(Video $video): QuotaNeed
    {
        $credits = self::creditsOf($this->pausedSteps($video, PauseReason::Quota)) + $this->inFlight->total();

        $subscription = $this->account->trySubscription(ElevenLabsAccount::JOB_MAX_AGE_SECONDS);
        $quota = $subscription === null ? null : ElevenLabsAccount::quota($subscription);

        return new QuotaNeed($subscription, $quota, $credits, $quota === null ? null : $this->quotaGate->check($quota, $credits));
    }

    /**
     * «Liberar créditos extras» (decision 60): approves `$extraCredits` for the current cycle (valid for every video)
     * and resumes this video. Serialised per provider and checked again under the lock.
     *
     * @throws InvalidArgumentException when the cycle is unknown or `$extraCredits` is below the shortfall
     * @throws ApprovalNotNeeded when no step is paused for the quota any more, or the extras already approved cover
     *                           it (then the video is resumed); nothing written
     * @throws LockTimeoutException when another quota approval holds the lock for too long
     */
    public function approveQuota(Video $video, int $extraCredits, User $by, ?string $note = null): ProviderQuotaApproval
    {
        return Cache::lock(self::quotaApprovalLockKey(ElevenLabsAccount::PROVIDER), self::APPROVAL_LOCK_SECONDS)->block(
            self::APPROVAL_LOCK_WAIT_SECONDS,
            function () use ($video, $extraCredits, $by, $note): ProviderQuotaApproval {
                if (! $this->isPausedFor($video, PauseReason::Quota)) {
                    throw ApprovalNotNeeded::quota();
                }

                $need = $this->quotaNeed($video);

                if ($need->quota === null) {
                    throw new InvalidArgumentException('A ElevenLabs não informou o ciclo atual da conta; não é possível liberar créditos extras.');
                }

                if ($need->check?->allowed === true) {
                    $this->resume($video);

                    throw ApprovalNotNeeded::quotaCovered();
                }

                if ($extraCredits < $need->shortfall()) {
                    throw new InvalidArgumentException(sprintf(
                        'Libere ao menos %s créditos (o que falta para as etapas pausadas).',
                        UsdFormat::credits($need->shortfall()),
                    ));
                }

                $approval = $this->quotaGate->approve($need->quota, $extraCredits, $by, $note);
                $this->account->forget();
                $this->resume($video);

                return $approval;
            },
        );
    }

    /**
     * ElevenLabs credits of the steps (scene audio and music; images use none).
     *
     * @param  list<PipelineStep>  $steps
     */
    private static function creditsOf(array $steps): int
    {
        return array_sum(array_map(static fn (PipelineStep $step): int => match ($step->step) {
            PipelineStepName::Audio => ElevenLabsInFlight::audioCredits($step),
            PipelineStepName::Music => ElevenLabsInFlight::musicCredits($step),
            default => 0,
        }, $steps));
    }

    /**
     * Why the account cannot cover `$credits` now (pt_BR), null when it can.
     */
    private function quotaResumeReason(int $credits): ?string
    {
        $subscription = $this->account->trySubscription(ElevenLabsAccount::JOB_MAX_AGE_SECONDS);

        if ($subscription === null) {
            return 'Não foi possível ler os créditos da ElevenLabs agora (indisponível): tente de novo em instantes.';
        }

        $quota = ElevenLabsAccount::quota($subscription);

        if ($quota === null) {
            $shortfall = max(0, $subscription->characterCount + $credits - $subscription->characterLimit);

            return $shortfall === 0 ? null : sprintf(
                'Faltam %s créditos da ElevenLabs (usados %s de %s) e o plano não informa a data de renovação do ciclo, '
                .'então não há como liberar créditos extras: verifique o plano da conta.',
                UsdFormat::credits($shortfall),
                UsdFormat::credits($subscription->characterCount),
                UsdFormat::credits($subscription->characterLimit),
            );
        }

        $check = $this->quotaGate->check($quota, $credits);

        return $check->allowed ? null : sprintf(
            'Ainda faltam %s créditos da ElevenLabs no ciclo atual (usados %s de %s, extras aprovados %s): use «Liberar créditos extras».',
            UsdFormat::credits($check->shortfall),
            UsdFormat::credits($check->used),
            UsdFormat::credits($check->limit),
            UsdFormat::credits($check->approvedExtra),
        );
    }
}
