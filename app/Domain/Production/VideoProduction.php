<?php

declare(strict_types=1);

namespace App\Domain\Production;

use App\Domain\Audio\ApprovalNotNeeded;
use App\Domain\Audio\AudioProduction;
use App\Domain\Audio\AudioStepMarkers;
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
use App\Domain\Render\RenderProduction;
use App\Domain\Thumbnails\ThumbnailProduction;
use App\Domain\Visuals\SceneImageMarkers;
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
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * A video's production across its parts, as driven from the panel (decisions 49, 59, 60, 69, 72, 74, 80):
 *
 * - «Produzir» ({@see start()}): checks every part first ({@see blockers()}: the voice and ElevenLabs checks of the
 *   audio, the images' plan and `GEMINI_API_KEY` when an image must be generated), then creates, in one transaction,
 *   the video, its `audio` steps (one per scene) and `captions` step, the `seo` step, the `music` step (when the
 *   script has `music`), the `visual` steps (one per image scene) and the `thumbnail` step (one art × three layouts,
 *   decision 99; long videos only, decision 101). Jobs dispatched inside the transaction are
 *   pushed only after it commits (`after_commit` on the Redis queue connections), and the audio is dispatched after
 *   the commit: an exception inside the transaction leaves nothing half-created and no job runs for an uncommitted
 *   step. When the queue refuses a push after the commit, the video exists: the steps that did not reach the queue
 *   are marked `failed` with {@see QUEUE_UNAVAILABLE} and {@see ProductionDispatchFailed} is thrown (T14d M1);
 * - the pauses of every paid step type (`audio`, `visual`, `music`, `thumbnail`; {@see PauseReason}) and what resumes them:
 *   «Aprovar novo teto» ({@see approveBudget()}) and «Liberar créditos extras» ({@see approveQuota()}) resume only
 *   the steps paused for their own reason; «Retomar» ({@see resumeWithoutApproval()}) resumes every paused step when
 *   both gates pass now, and first queues again the steps no job will pick up ({@see requeueStuck()}), so a stuck
 *   video can always be recovered. Resuming goes through each step's own service ({@see AudioProduction::resume()},
 *   {@see VisualProduction::resume()}, {@see MusicProduction::resume()}), and each job checks its gates again.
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

    /** `error` of a step the queue refused at «Produzir» (never ran; «Tentar de novo» or «Retomar» queue it). */
    public const string QUEUE_UNAVAILABLE = 'Fila indisponível ao iniciar a produção; use Tentar de novo.';

    /** Step types that can be paused by a gate, in the order they are listed and resumed. */
    private const array PAUSABLE_STEPS = [PipelineStepName::Audio, PipelineStepName::Visual, PipelineStepName::Music, PipelineStepName::Thumbnail];

    public function __construct(
        private AudioProduction $audio,
        private VisualProduction $visuals,
        private MusicProduction $music,
        private ElevenLabsAccount $account,
        private VideoBudget $budget,
        private QuotaGate $quotaGate,
        private ElevenLabsInFlight $inFlight,
        private AudioStepMarkers $markers,
        private RenderProduction $render,
        private ThumbnailProduction $thumbnails,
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
     * The video «Produzir» would create, unsaved (the long video, or the Short of a short script; no `short_key`), a
     * test video when `$testMode` (decision 93).
     */
    public function draft(ScriptRevision $revision, bool $testMode = false): Video
    {
        $script = Script::query()->findOrFail($revision->script_id);

        return new Video([
            'script_revision_id' => $revision->getKey(),
            'kind' => VideoKind::from($script->format->value),
            'short_key' => null,
            'test_mode' => $testMode,
            'status' => VideoStatus::Draft,
        ]);
    }

    /**
     * Why «Produzir» is not possible for the revision now (pt_BR); empty when it is. `$draft` is the video to plan
     * the images for (default: {@see draft()}). `$testMode`: «Produzir em modo teste» (decision 93), where a plan
     * without `pcm_44100` does not block.
     *
     * @return list<string>
     */
    public function blockers(ScriptRevision $revision, ?Video $draft = null, bool $testMode = false): array
    {
        $reasons = $this->audio->blockers($revision, $testMode);
        $draft ??= $this->draft($revision, $testMode);

        try {
            $images = $this->visuals->plan($draft);
        } catch (VisualScriptException $exception) {
            return [...$reasons, $exception->getMessage()];
        }

        // A predicted bank clip can still turn into an image when the real audio does not fit it (T18f L5).
        $scenes = array_filter($images, static fn (ImagePlan $plan): bool => $plan->needsImage());
        $thumbnail = ThumbnailProduction::appliesTo($draft) ? $this->thumbnails->plan($draft) : null;
        $thumbnailToGenerate = $thumbnail !== null && ! $thumbnail->reused;

        if ($scenes === [] && ! $thumbnailToGenerate) {
            return $reasons;
        }

        return [...$reasons, ...$this->visuals->blockers(thumbnailOnly: $scenes === [])];
    }

    /**
     * Whether «Produzir em modo teste» is offered: the ElevenLabs plan was read and cannot produce `pcm_44100`
     * (decision 93). When the plan cannot be read, only «Produzir» is shown, as before.
     */
    public function testModeOffered(): bool
    {
        return $this->audio->testModeOffered();
    }

    /**
     * Why a test video gets no track (pt_BR, e.g. «sem trilha (plano free)»); null when the plan allows music. The
     * Music API is for paid plans only; an unreadable plan counts as not allowed (nothing paid by surprise).
     */
    public function testMusicSkipped(): ?string
    {
        $subscription = $this->account->trySubscription();

        if ($subscription === null) {
            return 'sem trilha (plano da ElevenLabs não confirmado)';
        }

        return $subscription->canComposeMusic()
            ? null
            : sprintf('sem trilha (plano %s)', $subscription->tier !== null && $subscription->tier !== '' ? $subscription->tier : 'desconhecido');
    }

    /**
     * Numbers of the «Produzir» confirmation (reads the ElevenLabs account for the credits, memoised per request).
     * `$testMode`: «Produzir em modo teste» (audio at 24 kHz; music only when the plan allows it).
     */
    public function plan(ScriptRevision $revision, ?Video $draft = null, bool $testMode = false): ProductionSummary
    {
        $draft ??= $this->draft($revision, $testMode);
        $images = null;
        $problem = null;

        try {
            $images = $this->visuals->plan($draft);
        } catch (VisualScriptException $exception) {
            $problem = $exception->getMessage();
        }

        $musicSkipped = $testMode ? $this->testMusicSkipped() : null;

        return new ProductionSummary(
            audio: $this->audio->plan($revision, testMode: $testMode),
            images: $images,
            imagesProblem: $problem,
            music: $musicSkipped === null ? $this->music->plan($draft) : null,
            musicSkipped: $musicSkipped,
            thumbnail: ThumbnailProduction::appliesTo($draft) ? $this->thumbnails->plan($draft) : null,
        );
    }

    /**
     * «Produzir»: creates the video and the steps of every part in one transaction, then dispatches. Serialised per
     * revision: a second call while one runs (double click) is refused. `$testMode`: «Produzir em modo teste»
     * (decision 93): a test video, narration at 24 kHz, no `music` step when the plan does not allow music.
     *
     * @throws ProductionBlocked when {@see blockers()} is not empty, the images cannot be planned or another
     *                           «Produzir» of the revision is running (nothing is created)
     */
    public function start(ScriptRevision $revision, bool $testMode = false): Video
    {
        $lock = Cache::lock(AudioProduction::produceLockKey((string) $revision->getKey()), AudioProduction::PRODUCE_LOCK_SECONDS);

        if (! $lock->get()) {
            throw ProductionBlocked::alreadyStarting();
        }

        try {
            return $this->startLocked($revision, $testMode);
        } finally {
            $lock->release();
        }
    }

    private function startLocked(ScriptRevision $revision, bool $testMode): Video
    {
        $blockers = $this->blockers($revision, testMode: $testMode);
        if ($blockers !== []) {
            throw new ProductionBlocked($blockers);
        }

        $plan = $this->audio->plan($revision, withSubscription: false, testMode: $testMode);
        $withMusic = ! $testMode || $this->testMusicSkipped() === null;
        $created = null;

        try {
            $video = DB::transaction(function () use ($revision, $plan, $withMusic, &$created): Video {
                $video = $this->audio->createVideo($revision, $plan);
                $created = $video;

                PipelineStep::query()->create([
                    'video_id' => $video->getKey(),
                    'step' => PipelineStepName::Seo,
                    'scene_key' => null,
                    'status' => PipelineStepStatus::Pending,
                    'attempts' => 0,
                    'estimated_cost_usd' => null,
                ]);

                // Both create their steps and queue them; the push waits for the commit (`after_commit`). A test video
                // gets no track when the plan does not allow music (decision 93).
                if ($withMusic) {
                    $this->music->start($video);
                }
                $this->visuals->start($video);
                // One art × three layouts (decision 99); does not wait for the audio. Long videos only (decision 101).
                if (ThumbnailProduction::appliesTo($video)) {
                    $this->thumbnails->start($video);
                }

                return $video;
            });
        } catch (VisualScriptException $exception) {
            throw new ProductionBlocked([$exception->getMessage()]);
        } catch (Throwable $exception) {
            // Thrown inside the transaction: rolled back, nothing exists. Thrown by the pushes the commit runs
            // (music and images): the video and its steps exist, and the audio was not dispatched yet.
            if (! $created instanceof Video || ! Video::query()->whereKey($created->getKey())->exists()) {
                throw $exception;
            }

            throw $this->dispatchFailed($created, $exception, audioOnly: false);
        }

        try {
            $this->audio->dispatch($video);
        } catch (Throwable $exception) {
            throw $this->dispatchFailed($video, $exception, audioOnly: true);
        }

        return $video->refresh();
    }

    /**
     * After the video exists, the queue refused a push (T14d M1): logs it, marks the paid steps that did not reach
     * the queue `failed` with {@see QUEUE_UNAVAILABLE} (their queued markers and the music unique lock removed, so
     * «Tentar de novo» and «Retomar» can queue them) and returns the exception for the panel.
     *
     * `$audioOnly`: the music and image pushes went through (the commit ran them all) and only the audio failed.
     * Otherwise a commit push failed: the audio was never dispatched and every pending music and image step counts
     * as not queued. A push that did go through before the failing one may still run its job: the step then becomes
     * `done` (or fails), and the paid call stays single thanks to each generator's in-flight guard.
     */
    private function dispatchFailed(Video $video, Throwable $exception, bool $audioOnly): ProductionDispatchFailed
    {
        Log::error('«Produzir»: a fila recusou os jobs depois de criar o vídeo.', [
            'video_id' => $video->getKey(),
            'exception' => $exception,
        ]);

        $failed = 0;
        // Character scene steps wait for the audio of every scene on purpose (decision 104): the queue did not refuse them.
        $waiting = $audioOnly ? [] : $this->visuals->stepsWaitingForAudio($video);
        $steps = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->whereIn('step', $audioOnly ? [PipelineStepName::Audio] : self::PAUSABLE_STEPS)
            ->where('status', PipelineStepStatus::Pending)
            ->get();

        foreach ($steps as $step) {
            if (in_array((string) $step->getKey(), $waiting, true)) {
                continue;
            }

            // An audio job pushed before the failing one keeps its marker (the others were removed by the dispatch).
            if ($step->step === PipelineStepName::Audio && $this->markers->isQueued((string) $step->getKey())) {
                continue;
            }

            $this->forgetQueued($step);
            $failed += PipelineStep::query()
                ->whereKey($step->getKey())
                ->where('status', PipelineStepStatus::Pending->value)
                ->update(['status' => PipelineStepStatus::Failed->value, 'error' => self::QUEUE_UNAVAILABLE, 'finished_at' => now()]);
        }

        return new ProductionDispatchFailed($video->refresh(), $failed, $exception);
    }

    /**
     * Removes what says a job of the step is queued (audio and image markers, the music unique lock). Best effort:
     * the cache may be the thing that is down; {@see requeueStuck()} removes them again before queueing.
     */
    private function forgetQueued(PipelineStep $step): void
    {
        $id = (string) $step->getKey();

        try {
            match ($step->step) {
                PipelineStepName::Audio => $this->markers->release($id),
                PipelineStepName::Visual => SceneImageMarkers::clearQueued($id),
                PipelineStepName::Music => $this->music->releaseQueued($step),
                PipelineStepName::Thumbnail => $this->thumbnails->releaseQueued($step),
                default => null,
            };
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Whether a job of the step is queued, waiting a retry or running (its marker or unique lock is held).
     */
    private function isQueued(PipelineStep $step): bool
    {
        $id = (string) $step->getKey();

        return match ($step->step) {
            PipelineStepName::Audio => $this->markers->isQueued($id),
            PipelineStepName::Visual => SceneImageMarkers::isQueued($id),
            PipelineStepName::Music => $this->music->isQueued($step),
            PipelineStepName::Thumbnail => $this->thumbnails->isQueued($step),
            default => true,
        };
    }

    /**
     * The video's paid steps (`audio`, `visual`, `music`, `thumbnail`) that no job will pick up: `pending` with no
     * queued marker or unique lock (a dispatch lost), or `failed` with {@see QUEUE_UNAVAILABLE} (the queue refused them
     * at «Produzir»); a `thumbnail` step whose art is done but whose options were never composed
     * ({@see ThumbnailProduction::stuckSteps()}); then its `render` steps in the same situation
     * ({@see RenderProduction::stuckSteps()}). «Retomar» queues them again ({@see requeueStuck()}).
     *
     * @return list<PipelineStep>
     */
    public function stuckSteps(Video $video): array
    {
        // Character scene steps wait for the audio of every scene on purpose (decision 104): not stuck.
        $waiting = $this->visuals->stepsWaitingForAudio($video);

        $paid = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->whereIn('step', self::PAUSABLE_STEPS)
            ->whereIn('status', [PipelineStepStatus::Pending, PipelineStepStatus::Failed])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (PipelineStep $step): bool => self::isQueueUnavailable($step)
                || ($step->status === PipelineStepStatus::Pending && ! $this->isQueued($step)
                    && ! in_array((string) $step->getKey(), $waiting, true)))
            ->values()
            ->all();

        $ids = array_map(static fn (PipelineStep $step): string => (string) $step->getKey(), $paid);
        $thumbnail = array_values(array_filter(
            $this->thumbnails->stuckSteps($video),
            static fn (PipelineStep $step): bool => ! in_array((string) $step->getKey(), $ids, true),
        ));

        return [...$paid, ...$thumbnail, ...$this->render->stuckSteps($video)];
    }

    public function hasStuckSteps(Video $video): bool
    {
        return $this->stuckSteps($video) !== [];
    }

    /**
     * The recovery path of «Retomar» (T14d M1): steps failed with {@see QUEUE_UNAVAILABLE} back to `pending` (their
     * stale markers and lock removed first), then every `pending` audio, image and music step without a queued job
     * is queued, each through its own service. The jobs check their gates.
     *
     * @return int number of jobs queued
     */
    public function requeueStuck(Video $video): int
    {
        $steps = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->whereIn('step', self::PAUSABLE_STEPS)
            ->where('status', PipelineStepStatus::Failed)
            ->where('error', self::QUEUE_UNAVAILABLE)
            ->get();

        foreach ($steps as $step) {
            $this->forgetQueued($step);
            PipelineStep::query()
                ->whereKey($step->getKey())
                ->where('status', PipelineStepStatus::Failed->value)
                ->where('error', self::QUEUE_UNAVAILABLE)
                ->update(['status' => PipelineStepStatus::Pending->value, 'error' => null, 'finished_at' => null]);
        }

        return $this->audio->dispatch($video)
            + $this->visuals->dispatch($video)
            + ($this->music->dispatch($video) ? 1 : 0)
            + ($this->thumbnails->dispatch($video) ? 1 : 0)
            + $this->render->requeueStuck($video);
    }

    public static function isQueueUnavailable(PipelineStep $step): bool
    {
        return $step->status === PipelineStepStatus::Failed && $step->error === self::QUEUE_UNAVAILABLE;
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
     * Paused steps back to `pending` (the video back to `producing`) and queued again, each through its own
     * service; the jobs check their gates again. With `$reason`, only the steps paused for it (T14d L3): a budget
     * approval never resumes a step waiting for credits, nor the reverse. Images pause only for the budget, so they
     * are left alone for {@see PauseReason::Quota}. When steps paused for the other reason remain, the video stays
     * `paused_budget`.
     *
     * @return int number of jobs queued
     */
    public function resume(Video $video, ?PauseReason $reason = null): int
    {
        $queued = $this->audio->resume($video, $reason)
            + ($reason === PauseReason::Quota ? 0 : $this->visuals->resume($video))
            + ($this->music->resume($video, $reason) ? 1 : 0)
            + ($this->thumbnails->resume($video, $reason) ? 1 : 0);

        $video->refresh();
        if ($video->status === VideoStatus::Producing && $this->isPaused($video)) {
            $video->forceFill(['status' => VideoStatus::PausedBudget])->save();
        }

        return $queued;
    }

    /**
     * «Retomar» (T09b M3, every step type): queues again the steps no job will pick up ({@see requeueStuck()}),
     * then checks both gates again now and resumes the paused steps without writing any approval when they pass
     * (e.g. the channel budget was raised or the credits renewed). Otherwise the paused steps stay paused and the
     * reasons say which approval is still needed — or, when ElevenLabs gives no cycle date, that the plan must be
     * checked.
     */
    public function resumeWithoutApproval(Video $video): ResumeAttempt
    {
        $paused = $this->pausedSteps($video);
        $requeued = $this->requeueStuck($video);

        if ($paused === []) {
            return $requeued > 0
                ? new ResumeAttempt(true, $requeued, [])
                : new ResumeAttempt(false, 0, ['Nenhuma etapa deste vídeo está pausada nem parada sem job na fila.']);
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
            if ($requeued > 0) {
                $reasons[] = sprintf('%d etapa(s) parada(s) sem job voltaram para a fila; as pausadas continuam pausadas.', $requeued);
            }

            return new ResumeAttempt(false, $requeued, $reasons);
        }

        return new ResumeAttempt(true, $requeued + $this->resume($video), []);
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
                $this->resume($video, PauseReason::Budget);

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
                    $this->resume($video, PauseReason::Quota);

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
                $this->resume($video, PauseReason::Quota);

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
