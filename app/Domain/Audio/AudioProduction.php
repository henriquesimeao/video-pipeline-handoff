<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use App\Domain\Audio\ElevenLabs\ElevenLabsAccount;
use App\Domain\Audio\ElevenLabs\ElevenLabsInvalidRequest;
use App\Domain\Costs\BudgetCheck;
use App\Domain\Costs\CostEstimator;
use App\Domain\Costs\CostMath;
use App\Domain\Costs\QuotaGate;
use App\Domain\Costs\UsdFormat;
use App\Domain\Costs\VideoBudget;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\Renderer;
use App\Enums\VideoKind;
use App\Enums\VideoStatus;
use App\Exceptions\MissingPriceException;
use App\Jobs\Audio\GenerateSceneAudio;
use App\Models\BudgetApproval;
use App\Models\PipelineStep;
use App\Models\ProviderQuotaApproval;
use App\Models\ScriptRevision;
use App\Models\User;
use App\Models\Video;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Audio production of a video, as driven from the panel (decisions 49, 56, 59, 60):
 * «Produzir» ({@see start()}), «Retomar» ({@see resumeWithoutApproval()}), resuming after an approval,
 * «Refazer áudio» and «Tentar de novo».
 *
 * «Produzir» creates the video (`producing`), one `audio` step per scene (with its estimate, 0 when the audio will be
 * reused) and one `captions` step, then dispatches the scenes on queue `audio`: as a chain in script order when the
 * voice's model supports request stitching (decision 51), else as a batch in parallel. It is serialised per revision
 * (a double click never creates two videos at once).
 *
 * Only `pending` steps that are not already queued or waiting a retry are dispatched ({@see AudioStepMarkers}), and a
 * video never runs two chains: while its chain runs, other pending steps go as single jobs. Approvals are serialised
 * (per video for the budget, per provider for the quota) and checked again under the lock, so a second submit writes
 * nothing ({@see ApprovalNotNeeded}).
 *
 * Steps are never deleted and recreated (assets, ledger rows and approvals point to them): redoing resets the status.
 */
final readonly class AudioProduction
{
    /** `provider_voice_id` of the DemoSeeder's voice: never sent to ElevenLabs. */
    public const string DEMO_VOICE_ID = 'demo-voice-id';

    /** Lifetime of the «Produzir» lock of a revision (creating the video and its steps takes well under it). */
    public const int PRODUCE_LOCK_SECONDS = 30;

    public const int APPROVAL_LOCK_SECONDS = 30;

    public const int APPROVAL_LOCK_WAIT_SECONDS = 10;

    public function __construct(
        private ElevenLabsAccount $account,
        private CostEstimator $estimator,
        private VideoBudget $budget,
        private QuotaGate $quotaGate,
        private SceneAudioAssets $assets,
        private SceneAudioGenerator $generator,
        private AudioStepMarkers $markers,
    ) {}

    public static function produceLockKey(string $revisionId): string
    {
        return "produce:{$revisionId}";
    }

    public static function budgetApprovalLockKey(string $videoId): string
    {
        return "budget-approval:{$videoId}";
    }

    public static function quotaApprovalLockKey(string $provider): string
    {
        return "quota-approval:{$provider}";
    }

    /**
     * Why «Produzir» is not possible for the revision now (pt_BR); empty when it is. Includes the account's plan
     * when it can be read (the panel read is memoised per request): below Pro, `pcm_44100` is refused (decision 66).
     *
     * @return list<string>
     */
    public function blockers(ScriptRevision $revision): array
    {
        $script = AudioScript::for($revision);
        $reasons = [];

        if ($script->channel->trashed()) {
            $reasons[] = 'O canal deste roteiro foi excluído: restaure-o em Canais.';
        }

        if ($script->voice === null) {
            $reasons[] = 'A voz do canal foi excluída: restaure-a em Vozes ou escolha outra voz no canal.';
        } elseif ($script->voice->provider_voice_id === self::DEMO_VOICE_ID) {
            $reasons[] = 'A voz do canal é a de demonstração («'.self::DEMO_VOICE_ID.'»): cadastre o voice_id real da ElevenLabs em Vozes.';
        }

        if (! $this->account->hasApiKey()) {
            $reasons[] = 'ELEVENLABS_API_KEY não está configurada no .env.';
        } else {
            $subscription = $this->account->trySubscription();

            if ($subscription !== null && ! $subscription->canProducePcm44100()) {
                $reasons[] = sprintf(
                    'O plano da ElevenLabs (%s) não gera áudio em 44,1 kHz (pcm_44100), o formato de produção: '
                    .'assine o Pro ou superior antes de produzir (decisão 66).',
                    $subscription->tier !== null && $subscription->tier !== '' ? '«'.$subscription->tier.'»' : 'desconhecido',
                );
            }
        }

        if ($script->scenes->count() === 0) {
            $reasons[] = 'Esta revisão não tem cenas.';
        }

        return $reasons;
    }

    /**
     * Numbers of the «Produzir» confirmation. `$withSubscription` false skips the ElevenLabs call.
     */
    public function plan(ScriptRevision $revision, bool $withSubscription = true): ProductionPlan
    {
        $script = AudioScript::for($revision);
        $priceProblem = $this->priceProblem();
        $scenes = [];

        foreach ($script->scenes->scenes as $scene) {
            $scenes[] = $this->scenePlan($script, $scene, $priceProblem === null);
        }

        $sent = array_values(array_filter($scenes, static fn (ScenePlan $scene): bool => ! $scene->reused));
        $kind = VideoKind::from($script->script->format->value);

        return new ProductionPlan(
            scenes: $scenes,
            characters: array_sum(array_map(static fn (ScenePlan $scene): int => $scene->characters, $sent)),
            credits: array_sum(array_map(static fn (ScenePlan $scene): int => $scene->credits, $sent)),
            reusedScenes: count($scenes) - count($sent),
            estimatedCostUsd: $priceProblem === null
                ? CostMath::add(...array_map(static fn (ScenePlan $scene): string => $scene->estimatedCostUsd ?? '0', $scenes))
                : null,
            priceProblem: $priceProblem,
            kind: $kind,
            renderer: $this->renderer($script),
            channelBudgetUsd: (string) ($kind === VideoKind::Short ? $script->channel->budget_short_usd : $script->channel->budget_long_usd),
            subscription: $withSubscription ? $this->account->trySubscription() : null,
            concurrentVideos: Video::query()
                ->where('script_revision_id', $revision->getKey())
                ->whereIn('status', [VideoStatus::Producing, VideoStatus::PausedBudget])
                ->count(),
        );
    }

    /**
     * «Produzir»: creates the video and its steps in one transaction, then dispatches the audio. Serialised per
     * revision: a second call while one runs (double click) is refused.
     *
     * @throws ProductionBlocked when {@see blockers()} is not empty or another «Produzir» of the revision is running
     */
    public function start(ScriptRevision $revision): Video
    {
        $lock = Cache::lock(self::produceLockKey((string) $revision->getKey()), self::PRODUCE_LOCK_SECONDS);

        if (! $lock->get()) {
            throw new ProductionBlocked(['Esta revisão já está sendo enviada para produção agora (clique duplo?): '
                .'nenhum vídeo novo foi criado. Confira a lista de vídeos.']);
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

        $plan = $this->plan($revision, withSubscription: false);

        $video = DB::transaction(function () use ($revision, $plan): Video {
            $video = Video::query()->create([
                'script_revision_id' => $revision->getKey(),
                'kind' => $plan->kind,
                'short_key' => null,
                'renderer' => $plan->renderer,
                'status' => VideoStatus::Producing,
            ]);

            foreach ($plan->scenes as $scene) {
                PipelineStep::query()->create([
                    'video_id' => $video->getKey(),
                    'step' => PipelineStepName::Audio,
                    'scene_key' => $scene->sceneId,
                    'status' => PipelineStepStatus::Pending,
                    'attempts' => 0,
                    'estimated_cost_usd' => $scene->estimatedCostUsd,
                ]);
            }

            PipelineStep::query()->create([
                'video_id' => $video->getKey(),
                'step' => PipelineStepName::Captions,
                'scene_key' => null,
                'status' => PipelineStepStatus::Pending,
                'attempts' => 0,
                'estimated_cost_usd' => null,
            ]);

            return $video;
        });

        $this->dispatch($video);

        return $video;
    }

    /**
     * Queues the video's `pending` audio steps that are not queued yet ({@see AudioStepMarkers}): a chain in script
     * order with a stitching model, else a batch. While a chain of the video runs, the steps go as single jobs.
     *
     * @return int number of jobs queued
     */
    public function dispatch(Video $video): int
    {
        $script = AudioScript::for(ScriptRevision::query()->findOrFail($video->script_revision_id));
        $steps = array_values(array_filter(
            $this->audioSteps($video, $script, PipelineStepStatus::Pending),
            fn (PipelineStep $step): bool => ! $this->markers->isQueued((string) $step->getKey()),
        ));

        if ($steps === []) {
            return 0;
        }

        $videoId = (string) $video->getKey();
        $chainToken = (string) Str::ulid();

        if ($script->stitching() && $this->markers->claimChain($videoId, $chainToken)) {
            $ids = $this->claim($steps);

            if ($ids === []) {
                $this->markers->endChain($videoId, $chainToken);

                return 0;
            }

            $jobs = array_map(static fn (string $id): GenerateSceneAudio => new GenerateSceneAudio($id, false, $chainToken), $ids);
            Bus::chain($jobs)->onQueue(GenerateSceneAudio::QUEUE)->dispatch();

            return count($jobs);
        }

        $ids = $this->claim($steps);

        if ($ids === []) {
            return 0;
        }

        if ($script->stitching()) {
            // The video's chain is running: never a second chain.
            foreach ($ids as $id) {
                GenerateSceneAudio::dispatch($id);
            }

            return count($ids);
        }

        Bus::batch(array_map(static fn (string $id): GenerateSceneAudio => new GenerateSceneAudio($id), $ids))
            ->name('Áudio do vídeo '.$videoId)
            ->allowFailures()
            ->onQueue(GenerateSceneAudio::QUEUE)
            ->dispatch();

        return count($ids);
    }

    /**
     * After an approval: paused audio steps back to `pending`, the video back to `producing`, and dispatch.
     *
     * @return int number of jobs queued
     */
    public function resume(Video $video): int
    {
        DB::transaction(function () use ($video): void {
            PipelineStep::query()
                ->where('video_id', $video->getKey())
                ->where('step', PipelineStepName::Audio)
                ->where('status', PipelineStepStatus::Paused)
                ->get()
                ->each(fn (PipelineStep $step): bool => $step->forceFill([
                    'status' => PipelineStepStatus::Pending,
                    'error' => null,
                ])->save());

            $video->refresh();
            if ($video->status === VideoStatus::PausedBudget) {
                $video->forceFill(['status' => VideoStatus::Producing])->save();
            }
        });

        return $this->dispatch($video);
    }

    /**
     * Whether some audio step of the video is paused (budget or quota).
     */
    public function isPaused(Video $video): bool
    {
        return PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Audio)
            ->where('status', PipelineStepStatus::Paused)
            ->exists();
    }

    /**
     * «Retomar» (T09b M3): checks both gates again now and resumes the paused scenes without writing any approval
     * when they pass (e.g. the channel budget was raised or the credits renewed). Otherwise nothing changes and the
     * reasons say which approval is still needed — or, when ElevenLabs gives no cycle date, that the plan must be
     * checked.
     */
    public function resumeWithoutApproval(Video $video): ResumeAttempt
    {
        $paused = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Audio)
            ->where('status', PipelineStepStatus::Paused)
            ->get();

        if ($paused->isEmpty()) {
            return new ResumeAttempt(false, 0, ['Nenhuma cena deste vídeo está pausada.']);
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

        $credits = (int) $paused->sum(fn (PipelineStep $step): int => $this->generator->creditsFor($step))
            + $this->generator->runningCredits();
        $quotaReason = $this->quotaResumeReason($credits);

        if ($quotaReason !== null) {
            $reasons[] = $quotaReason;
        }

        if ($reasons !== []) {
            return new ResumeAttempt(false, 0, $reasons);
        }

        return new ResumeAttempt(true, $this->resume($video), []);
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

    /**
     * Whether some audio step of the video is paused for `$reason`.
     */
    public function isPausedFor(Video $video, PauseReason $reason): bool
    {
        return PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Audio)
            ->where('status', PipelineStepStatus::Paused)
            ->pluck('error')
            ->contains(fn (?string $error): bool => PauseReason::of($error) === $reason);
    }

    /**
     * Limit prefilled in «Aprovar novo teto»: the projected total rounded up to the cent.
     */
    public function suggestedLimit(Video $video): string
    {
        return UsdFormat::ceilToCent($this->budget->check($video, '0')->projectedTotalUsd);
    }

    /**
     * «Aprovar novo teto» (decision 59): records the approval (linked to the first step paused for the budget) and
     * resumes the video. Serialised per video and checked again under the lock (T09b M4).
     *
     * @throws InvalidArgumentException when the limit is below the projected total or out of range
     * @throws ApprovalNotNeeded when no scene is paused for the budget any more (e.g. a second submit); nothing written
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
     * Credits the video needs from the account to resume (live reading, at most 30 s old).
     */
    public function quotaNeed(Video $video): QuotaNeed
    {
        $paused = $this->pausedSteps($video, PauseReason::Quota);
        $credits = array_sum(array_map(fn (PipelineStep $step): int => $this->generator->creditsFor($step), $paused))
            + $this->generator->runningCredits();

        $subscription = $this->account->trySubscription(ElevenLabsAccount::JOB_MAX_AGE_SECONDS);
        $quota = $subscription === null ? null : ElevenLabsAccount::quota($subscription);

        return new QuotaNeed($subscription, $quota, $credits, $quota === null ? null : $this->quotaGate->check($quota, $credits));
    }

    /**
     * «Liberar créditos extras» (decision 60): approves `$extraCredits` for the current cycle (valid for every video)
     * and resumes this video. Serialised per provider and checked again under the lock (T09b M4).
     *
     * @throws InvalidArgumentException when the cycle is unknown or `$extraCredits` is below the shortfall
     * @throws ApprovalNotNeeded when no scene is paused for the quota any more, or the extras already approved cover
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
                        'Libere ao menos %s créditos (o que falta para as cenas pausadas).',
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
     * Estimate of generating the step's scene again (no reuse); null without a usable price.
     */
    public function redoEstimate(PipelineStep $step): ?string
    {
        return $this->estimateOrNull($this->generator->creditsFor($step));
    }

    /**
     * «Refazer áudio»: generates the scene again (never reused); the video's old assets of that scene are replaced
     * and completion runs again (new narration and event). The force request survives a failed attempt, so a later
     * «Tentar de novo» generates again too (T09b M5).
     *
     * @throws InvalidArgumentException when the step is not a finished scene audio step
     * @throws AudioStepAlreadyQueued when a job for the step is already queued (nothing changed)
     */
    public function redo(PipelineStep $step): void
    {
        $this->assertSceneStep($step, PipelineStepStatus::Done);

        if (! $this->markers->claim((string) $step->getKey())) {
            throw AudioStepAlreadyQueued::forScene((string) $step->scene_key);
        }

        $this->markers->requestForce((string) $step->getKey());
        $step->forceFill([
            'status' => PipelineStepStatus::Pending,
            'error' => null,
            'finished_at' => null,
            'estimated_cost_usd' => $this->redoEstimate($step),
        ])->save();

        GenerateSceneAudio::dispatch((string) $step->getKey(), true);
    }

    /**
     * «Tentar de novo» on a failed step (reuse allowed: a step whose audio was paid but not recorded records it now;
     * after a failed «Refazer áudio», the scene is generated again).
     *
     * @throws InvalidArgumentException when the step is not a failed scene audio step
     * @throws AudioStepAlreadyQueued when a job for the step is already queued (nothing changed)
     */
    public function retry(PipelineStep $step): void
    {
        $this->assertSceneStep($step, PipelineStepStatus::Failed);

        if (! $this->markers->claim((string) $step->getKey())) {
            throw AudioStepAlreadyQueued::forScene((string) $step->scene_key);
        }

        $step->forceFill(['status' => PipelineStepStatus::Pending, 'error' => null, 'finished_at' => null])->save();

        GenerateSceneAudio::dispatch((string) $step->getKey());
    }

    /**
     * Marks the steps queued; returns the ids that were not queued already.
     *
     * @param  list<PipelineStep>  $steps
     * @return list<string>
     */
    private function claim(array $steps): array
    {
        $ids = [];

        foreach ($steps as $step) {
            if ($this->markers->claim((string) $step->getKey())) {
                $ids[] = (string) $step->getKey();
            }
        }

        return $ids;
    }

    private function scenePlan(AudioScript $script, ScriptScene $scene, bool $hasPrice): ScenePlan
    {
        $hash = null;
        $tooLong = false;

        try {
            $request = $script->request($scene);
            $hash = $request->inputHash();
            $characters = $request->characterCount();
        } catch (ElevenLabsInvalidRequest $exception) {
            $tooLong = $exception->errorCode === 'text_too_long';
            $model = $script->model();
            $characters = mb_strlen(DeliveryTags::apply($scene->narration, $scene->delivery, $model->audioTags ?? false));
        }

        $credits = $script->credits($scene);
        $reused = $hash !== null && $this->assets->findReusable($hash) !== null;

        return new ScenePlan(
            sceneId: $scene->sceneId,
            characters: $reused ? 0 : $characters,
            credits: $reused ? 0 : $credits,
            reused: $reused,
            tooLong: $tooLong,
            estimatedCostUsd: match (true) {
                ! $hasPrice => null,
                $reused => CostMath::amount('0'),
                default => $this->estimateOrNull($credits),
            },
        );
    }

    private function priceProblem(): ?string
    {
        try {
            $this->estimator->estimate(SceneAudioGenerator::PROVIDER, SceneAudioGenerator::SKU, 0, expectedBase: SceneAudioGenerator::UNIT_BASE);

            return null;
        } catch (MissingPriceException) {
            return SceneAudioGenerator::missingPrice();
        } catch (InvalidArgumentException) {
            return SceneAudioGenerator::priceNotInCredits();
        }
    }

    private function estimateOrNull(int $credits): ?string
    {
        try {
            return $this->estimator->estimate(
                SceneAudioGenerator::PROVIDER, SceneAudioGenerator::SKU, $credits, expectedBase: SceneAudioGenerator::UNIT_BASE,
            );
        } catch (MissingPriceException|InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Payload `renderer` (per-video override), else the channel default.
     */
    private function renderer(AudioScript $script): Renderer
    {
        $payload = $script->revision->getAttribute('payload');
        $override = is_array($payload) && is_string($payload['renderer'] ?? null) ? Renderer::tryFrom($payload['renderer']) : null;

        return $override ?? $script->channel->default_renderer;
    }

    /**
     * The video's audio steps with a status, in script order.
     *
     * @return list<PipelineStep>
     */
    private function audioSteps(Video $video, AudioScript $script, PipelineStepStatus $status): array
    {
        $order = array_flip($script->scenes->ids());

        /** @var Collection<int, PipelineStep> $steps */
        $steps = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Audio)
            ->where('status', $status)
            ->whereNotNull('scene_key')
            ->get();

        return $steps->sortBy(fn (PipelineStep $step): int => $order[(string) $step->scene_key] ?? PHP_INT_MAX)->values()->all();
    }

    /**
     * @return list<PipelineStep>
     */
    private function pausedSteps(Video $video, PauseReason $reason): array
    {
        $script = AudioScript::for(ScriptRevision::query()->findOrFail($video->script_revision_id));

        return array_values(array_filter(
            $this->audioSteps($video, $script, PipelineStepStatus::Paused),
            static fn (PipelineStep $step): bool => PauseReason::of($step->error) === $reason,
        ));
    }

    private function assertSceneStep(PipelineStep $step, PipelineStepStatus $status): void
    {
        $step->refresh();

        if ($step->step !== PipelineStepName::Audio || $step->scene_key === null || $step->status !== $status) {
            throw new InvalidArgumentException(sprintf(
                'Only a scene audio step with status "%s" can do that (step %s is "%s").',
                $status->value,
                $step->getKey(),
                $step->status->value,
            ));
        }
    }
}
