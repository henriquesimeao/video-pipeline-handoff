<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use App\Domain\Audio\ElevenLabs\ElevenLabsAccount;
use App\Domain\Audio\ElevenLabs\ElevenLabsInvalidRequest;
use App\Domain\Audio\ElevenLabs\Subscription;
use App\Domain\Audio\ElevenLabs\TtsResult;
use App\Domain\Costs\CostEstimator;
use App\Domain\Costs\CostMath;
use App\Domain\Production\VideoProduction;
use App\Domain\Render\RenderActivity;
use App\Domain\Render\RenderInProgress;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\Renderer;
use App\Enums\VideoKind;
use App\Enums\VideoStatus;
use App\Exceptions\MissingPriceException;
use App\Jobs\Audio\GenerateSceneAudio;
use App\Models\PipelineStep;
use App\Models\ScriptRevision;
use App\Models\Video;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Audio production of a video (decisions 49, 56): the audio part of «Produzir», resuming the audio steps after an
 * approval, «Refazer áudio» and «Tentar de novo».
 *
 * «Produzir» in the panel is {@see VideoProduction::start()}: it uses {@see blockers()}, {@see plan()},
 * {@see createVideo()} and {@see dispatch()} together with the images, the music and the SEO. {@see start()} is the
 * audio-only variant (video + audio/captions steps), kept for scripts and tests.
 *
 * The audio scenes are dispatched on queue `audio`: as a chain in script order when the voice's model supports request
 * stitching (decision 51), else as a batch in parallel.
 *
 * Only `pending` steps that are not already queued or waiting a retry are dispatched ({@see AudioStepMarkers}), and a
 * video never runs two chains: while its chain runs, other pending steps go as single jobs. When the queue refuses
 * the push, the markers taken for it (and the chain marker) are removed before the exception goes up, so the steps
 * can be queued again (T14d M1). Approvals, «Retomar» and the pause queries over every step type are in
 * {@see VideoProduction}.
 *
 * Steps are never deleted and recreated (assets, ledger rows and approvals point to them): redoing resets the status.
 */
final readonly class AudioProduction
{
    /** `provider_voice_id` of the DemoSeeder's voice: never sent to ElevenLabs. */
    public const string DEMO_VOICE_ID = 'demo-voice-id';

    /** Lifetime of the «Produzir» lock of a revision (creating the video and its steps takes well under it). */
    public const int PRODUCE_LOCK_SECONDS = 30;

    public function __construct(
        private ElevenLabsAccount $account,
        private CostEstimator $estimator,
        private SceneAudioAssets $assets,
        private SceneAudioGenerator $generator,
        private AudioStepMarkers $markers,
        private RenderActivity $render,
    ) {}

    public static function produceLockKey(string $revisionId): string
    {
        return "produce:{$revisionId}";
    }

    /**
     * Why the audio of the revision cannot be produced now (pt_BR); empty when it can. Includes the account's plan
     * when it can be read (the panel read is memoised per request): below Pro, `pcm_44100` is refused (decision 66)
     * — except for a test video (`$testMode`, decision 93), whose narration is PCM 24 kHz.
     *
     * @return list<string>
     */
    public function blockers(ScriptRevision $revision, bool $testMode = false): array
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
        } elseif (! $testMode) {
            $subscription = $this->account->trySubscription();

            if ($subscription !== null && ! $subscription->canProducePcm44100()) {
                $reasons[] = self::pcm44100Reason($subscription);
            }
        } else {
            // T14f L6: a test video only when the plan really cannot produce pcm_44100 (an unreadable plan does not block).
            $subscription = $this->account->trySubscription();

            if ($subscription !== null && $subscription->canProducePcm44100()) {
                $reasons[] = self::testModeNotNeededReason($subscription);
            }
        }

        if ($script->scenes->count() === 0) {
            $reasons[] = 'Esta revisão não tem cenas.';
        }

        return $reasons;
    }

    /**
     * Whether «Produzir em modo teste» is offered (decision 93): the account's plan was read and cannot produce
     * `pcm_44100`. When the plan cannot be read, nothing changes (no test mode offered, «Produzir» as before).
     */
    public function testModeOffered(): bool
    {
        if (! $this->account->hasApiKey()) {
            return false;
        }

        $subscription = $this->account->trySubscription();

        return $subscription !== null && ! $subscription->canProducePcm44100();
    }

    public static function testModeNotNeededReason(Subscription $subscription): string
    {
        return sprintf(
            'O plano da ElevenLabs (%s) gera áudio em 44,1 kHz: use «Produzir» (o modo teste é só para planos sem pcm_44100, decisão 93).',
            $subscription->tier !== null && $subscription->tier !== '' ? '«'.$subscription->tier.'»' : 'desconhecido',
        );
    }

    public static function pcm44100Reason(Subscription $subscription): string
    {
        return sprintf(
            'O plano da ElevenLabs (%s) não gera áudio em 44,1 kHz (pcm_44100), o formato de produção: '
            .'assine o Pro ou superior antes de produzir (decisão 66), ou use «Produzir em modo teste».',
            $subscription->tier !== null && $subscription->tier !== '' ? '«'.$subscription->tier.'»' : 'desconhecido',
        );
    }

    /**
     * Numbers of the audio part of the «Produzir» confirmation. `$withSubscription` false skips the ElevenLabs call.
     * `$testMode`: the requests (and so the reuse) at the test rate, 24 kHz (decision 93).
     */
    public function plan(ScriptRevision $revision, bool $withSubscription = true, bool $testMode = false): ProductionPlan
    {
        $script = AudioScript::for($revision, $testMode ? TtsResult::TEST_SAMPLE_RATE : TtsResult::SAMPLE_RATE);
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
            testMode: $testMode,
        );
    }

    /**
     * Audio only: creates the video with its audio and captions steps in one transaction, then dispatches the audio.
     * Serialised per revision (same lock as {@see VideoProduction::start()}): a second call while one runs is
     * refused. «Produzir» in the panel uses {@see VideoProduction::start()}.
     *
     * @throws ProductionBlocked when {@see blockers()} is not empty or another «Produzir» of the revision is running
     */
    public function start(ScriptRevision $revision): Video
    {
        $lock = Cache::lock(self::produceLockKey((string) $revision->getKey()), self::PRODUCE_LOCK_SECONDS);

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

        $plan = $this->plan($revision, withSubscription: false);
        $video = DB::transaction(fn (): Video => $this->createVideo($revision, $plan));

        $this->dispatch($video);

        return $video;
    }

    /**
     * Creates the video (`producing`, a test video when `$plan->testMode`), one `audio` step per scene of `$plan`
     * (with its estimate) and the `captions` step, without dispatching anything. Call inside a transaction, then
     * {@see dispatch()} after it commits.
     */
    public function createVideo(ScriptRevision $revision, ProductionPlan $plan): Video
    {
        $video = Video::query()->create([
            'script_revision_id' => $revision->getKey(),
            'kind' => $plan->kind,
            'short_key' => null,
            'renderer' => $plan->renderer,
            'test_mode' => $plan->testMode,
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

            try {
                Bus::chain($jobs)->onQueue(GenerateSceneAudio::QUEUE)->dispatch();
            } catch (Throwable $exception) {
                $this->unclaim($ids);
                $this->markers->endChain($videoId, $chainToken);

                throw $exception;
            }

            return count($jobs);
        }

        $ids = $this->claim($steps);

        if ($ids === []) {
            return 0;
        }

        if ($script->stitching()) {
            // The video's chain is running: never a second chain.
            foreach ($ids as $index => $id) {
                try {
                    GenerateSceneAudio::dispatch($id);
                } catch (Throwable $exception) {
                    $this->unclaim(array_slice($ids, $index));

                    throw $exception;
                }
            }

            return count($ids);
        }

        try {
            Bus::batch(array_map(static fn (string $id): GenerateSceneAudio => new GenerateSceneAudio($id), $ids))
                ->name('Áudio do vídeo '.$videoId)
                ->allowFailures()
                ->onQueue(GenerateSceneAudio::QUEUE)
                ->dispatch();
        } catch (Throwable $exception) {
            $this->unclaim($ids);

            throw $exception;
        }

        return count($ids);
    }

    /**
     * After an approval: paused audio steps back to `pending` (only those paused for `$reason` when given), the
     * video back to `producing`, and dispatch.
     *
     * @return int number of jobs queued
     */
    public function resume(Video $video, ?PauseReason $reason = null): int
    {
        DB::transaction(function () use ($video, $reason): void {
            PipelineStep::query()
                ->where('video_id', $video->getKey())
                ->where('step', PipelineStepName::Audio)
                ->where('status', PipelineStepStatus::Paused)
                ->get()
                ->filter(static fn (PipelineStep $step): bool => $reason === null || PauseReason::of($step->error) === $reason)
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
     * @throws RenderInProgress while the video's render is under way (nothing changed, T14f H1)
     */
    public function redo(PipelineStep $step): void
    {
        $this->assertSceneStep($step, PipelineStepStatus::Done);
        $this->render->assertIdle((string) $step->video_id);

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
     * @throws RenderInProgress while the video's render is under way (nothing changed, T14f H1)
     */
    public function retry(PipelineStep $step): void
    {
        $this->assertSceneStep($step, PipelineStepStatus::Failed);
        $this->render->assertIdle((string) $step->video_id);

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

    /**
     * Removes the queued markers of steps whose job could not be pushed (the queue refused it), so they can be
     * queued again.
     *
     * @param  list<string>  $ids
     */
    private function unclaim(array $ids): void
    {
        foreach ($ids as $id) {
            $this->markers->release($id);
        }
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
