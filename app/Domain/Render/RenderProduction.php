<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Domain\Audio\NarrationAssembler;
use App\Domain\Production\VideoProduction;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\Renderer as RendererName;
use App\Enums\VideoKind;
use App\Enums\VideoStatus;
use App\Jobs\Render\AssembleVideo;
use App\Jobs\Render\RenderScene;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The render of a video, as driven from the panel (decisions 86, 90–92):
 *
 * - «Renderizar» ({@see start()}): allowed when every `audio`, `visual`, `music` (when the video has one) and
 *   `captions` step is `done`, no render of the video is running, the video is not approved or published, the
 *   renderer answers `/health` (cached, {@see RendererHealthCheck}) and the video is a HyperFrames long video
 *   ({@see blockers()}). Creates (or resets: steps are never deleted) one `render` step per scene and one for the
 *   assembly, the video back to `producing`, then queues a {@see RenderScene} per scene. Scenes whose input hash
 *   already has a render file are reused by their job (no render); «Renderizar de novo» therefore renders only what
 *   changed, then the assembly;
 * - {@see completeIfReady()}: when every scene step is `done` (under a lock per video), queues {@see AssembleVideo}
 *   once;
 * - while a render is under way ({@see isInProgress()}), the audio, image and music of the video cannot be redone
 *   ({@see RenderActivity::assertIdle()});
 * - {@see finalIsStale()}: the final video no longer matches the current scenes or narration (an input changed after
 *   the render). The page says so and {@see Video::canUpload()} is false; the status is not changed;
 * - queue failures as in T14d: render steps no job will pick up are part of {@see stuckSteps()} and «Retomar» queues
 *   them again ({@see requeueStuck()}); steps the queue refused at «Renderizar» are `failed` with
 *   {@see VideoProduction::QUEUE_UNAVAILABLE}.
 */
final readonly class RenderProduction
{
    public const string HEALTH_CACHE_KEY = RendererHealthCheck::CACHE_KEY;

    public const int HEALTH_CACHE_SECONDS = RendererHealthCheck::CACHE_SECONDS;

    public const int LOCK_SECONDS = 30;

    public const int LOCK_WAIT_SECONDS = 10;

    public const string APPROVED_BLOCKER = 'Vídeo já aprovado: o render não pode mais ser refeito.';

    /** Steps that must be done before rendering (music only when the video has a `music` step). */
    private const array REQUIRED_STEPS = [
        PipelineStepName::Audio,
        PipelineStepName::Visual,
        PipelineStepName::Music,
        PipelineStepName::Captions,
    ];

    public function __construct(
        private ScenePlanner $planner,
        private RenderAssets $assets,
        private RendererClient $client,
        private RendererHealthCheck $healthCheck,
        private RenderActivity $activity,
        private NarrationAssembler $narration,
    ) {}

    public static function startLockKey(string $videoId): string
    {
        return "render-start:{$videoId}";
    }

    public static function completionLockKey(string $videoId): string
    {
        return "render-completion:{$videoId}";
    }

    /**
     * Why «Renderizar» is not possible now (pt_BR); empty when it is. The renderer's health is read last (cached),
     * only when nothing else blocks.
     *
     * @return list<string>
     */
    public function blockers(Video $video): array
    {
        $reasons = [];

        if (in_array($video->status, [VideoStatus::Approved, VideoStatus::Published], true)) {
            $reasons[] = self::APPROVED_BLOCKER;
        }

        if ($video->renderer === RendererName::Remotion) {
            $reasons[] = 'Remotion chega na T16: por enquanto só o HyperFrames renderiza. Troque o renderizador do canal ou o «renderer» do roteiro.';
        }

        if ($video->short_key !== null || $video->kind === VideoKind::Short) {
            $reasons[] = ScenePlanException::shortsNotYet()->getMessage();
        }

        $missing = $this->unfinishedSteps($video);
        if ($missing !== []) {
            $reasons[] = 'Ainda há etapas por concluir: '.implode(', ', $missing).'.';
        }

        if ($this->isInProgress($video)) {
            $reasons[] = 'O render deste vídeo está em andamento: aguarde terminar.';
        }

        if (! $this->client->hasToken()) {
            $reasons[] = 'RENDERER_TOKEN não está configurado no .env.';
        }

        if ($reasons === []) {
            $health = $this->health();

            if ($health['ok'] !== true || $health['hyperframes'] === null) {
                $reasons[] = sprintf(
                    'O renderer não está disponível (%s): suba o serviço com «docker compose up -d renderer».',
                    $health['problem'] ?? 'sem versão do HyperFrames',
                );
            }
        }

        return $reasons;
    }

    /**
     * The renderer's `/health`, cached ({@see RendererHealthCheck}).
     *
     * @return array{ok: bool, problem: string|null, hyperframes: string|null}
     */
    public function health(): array
    {
        return $this->healthCheck->current();
    }

    /**
     * Numbers of the «Renderizar» confirmation.
     *
     * @throws ScenePlanException
     */
    public function plan(Video $video): RenderPlan
    {
        $scenes = $this->planner->plan($video);
        $reused = [];

        foreach ($scenes as $scene) {
            if ($this->assets->findReusable($scene->inputHash, $scene->sceneId) !== null) {
                $reused[] = $scene->sceneId;
            }
        }

        return new RenderPlan($scenes, $reused, ScenePlanner::fps(), self::freeDiskBytes());
    }

    /**
     * Free space of the media volume (the `local` disk root), in bytes; null when unknown.
     */
    public static function freeDiskBytes(): ?int
    {
        try {
            $free = @disk_free_space(RenderAssets::disk()->path(''));
        } catch (Throwable) {
            return null;
        }

        return is_float($free) ? (int) $free : null;
    }

    /**
     * «Renderizar» / «Renderizar de novo». Serialised per video (double click → refused).
     *
     * @return int number of scene jobs queued
     *
     * @throws RenderBlocked when {@see blockers()} is not empty or the scenes cannot be planned (nothing changed)
     * @throws RenderDispatchFailed when the queue refused the jobs after the steps were reset
     */
    public function start(Video $video): int
    {
        $lock = Cache::lock(self::startLockKey((string) $video->getKey()), self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw RenderBlocked::alreadyStarting();
        }

        try {
            $video->refresh();
            $blockers = $this->blockers($video);
            if ($blockers !== []) {
                throw new RenderBlocked($blockers);
            }

            try {
                $plan = $this->plan($video);
            } catch (ScenePlanException $exception) {
                throw new RenderBlocked([$exception->getMessage()]);
            }

            $steps = DB::transaction(function () use ($video, $plan): array {
                $steps = [];
                foreach ($plan->scenes as $scene) {
                    $steps[] = $this->reset($video, $scene->sceneId);
                }
                $this->reset($video, null);

                $video->refresh();
                if ($video->status !== VideoStatus::Producing) {
                    $video->forceFill(['status' => VideoStatus::Producing])->save();
                }

                return $steps;
            });

            return $this->dispatchScenes($video, $steps);
        } finally {
            $lock->release();
        }
    }

    /**
     * When every scene render step of the video is `done`: queues the assembly once (under a lock per video; a job
     * already queued for it is never queued twice).
     *
     * @return bool whether the assembly was queued by this call
     *
     * @throws LockTimeoutException when another completion of the video holds the lock for too long
     */
    public function completeIfReady(Video $video): bool
    {
        return Cache::lock(self::completionLockKey((string) $video->getKey()), self::LOCK_SECONDS)->block(
            self::LOCK_WAIT_SECONDS,
            function () use ($video): bool {
                $assembly = RenderSteps::assemblyStep($video);

                if ($assembly === null || $assembly->status !== PipelineStepStatus::Pending || ! $this->scenesDone($video)) {
                    return false;
                }

                return $this->dispatchAssembly($assembly);
            },
        );
    }

    /**
     * Whether a render of the video is under way ({@see RenderActivity::isInProgress()}).
     */
    public function isInProgress(Video $video): bool
    {
        return $this->activity->isInProgress($video);
    }

    /**
     * Whether the video's final render no longer matches its inputs (T14f H1): a scene's input hash differs from the
     * one it was assembled with (`meta.scene_hashes`), a scene cannot be planned any more, or the narration file
     * changed (`meta.narration_sha256` vs the narration asset's checksum). False when there is no final video. A
     * final without those facts (rendered before they were stored) counts as stale. When the renderer is down, the
     * HyperFrames version the final was rendered with is used for the comparison.
     */
    public function finalIsStale(Video $video): bool
    {
        $final = $this->assets->final($video);

        if ($final === null) {
            return false;
        }

        $meta = RenderAssets::meta($final);
        $hashes = $meta['scene_hashes'] ?? null;
        $narrationSha = $meta['narration_sha256'] ?? null;

        if (! is_array($hashes) || $hashes === [] || ! is_string($narrationSha)) {
            return true;
        }

        $version = $this->healthCheck->hyperframesVersion() ?? (is_string($meta['hyperframes'] ?? null) ? $meta['hyperframes'] : null);

        try {
            $current = $this->planner->hashes($video, $version);
        } catch (ScenePlanException) {
            return true;
        }

        ksort($hashes, SORT_STRING);
        ksort($current, SORT_STRING);

        if ($hashes !== $current) {
            return true;
        }

        return $this->narration->narration($video)?->checksum !== $narrationSha;
    }

    /**
     * Render steps no job will pick up: failed with {@see VideoProduction::QUEUE_UNAVAILABLE}, a scene step
     * `pending`/`running` whose job is gone, or the assembly `pending`/`running` without a job once every scene is done.
     *
     * @return list<PipelineStep>
     */
    public function stuckSteps(Video $video): array
    {
        $scenesDone = $this->scenesDone($video);

        return array_values(array_filter($this->renderSteps($video), function (PipelineStep $step) use ($scenesDone): bool {
            if (VideoProduction::isQueueUnavailable($step)) {
                return true;
            }

            if (! in_array($step->status, [PipelineStepStatus::Pending, PipelineStepStatus::Running], true) || $this->isQueued($step)) {
                return false;
            }

            return $step->scene_key !== null || $scenesDone;
        }));
    }

    /**
     * «Retomar» for the render: steps failed with {@see VideoProduction::QUEUE_UNAVAILABLE} back to `pending`, then
     * a job for every stuck scene step and, when every scene is done, the assembly.
     *
     * @return int number of jobs queued
     */
    public function requeueStuck(Video $video): int
    {
        foreach ($this->renderSteps($video) as $step) {
            if (VideoProduction::isQueueUnavailable($step)) {
                $this->releaseLock($step);
                PipelineStep::query()
                    ->whereKey($step->getKey())
                    ->where('status', PipelineStepStatus::Failed->value)
                    ->where('error', VideoProduction::QUEUE_UNAVAILABLE)
                    ->update(['status' => PipelineStepStatus::Pending->value, 'error' => null, 'finished_at' => null]);
            }
        }

        $queued = 0;
        $scenesDone = $this->scenesDone($video);

        foreach ($this->stuckSteps($video) as $step) {
            if ($step->scene_key !== null) {
                $queued += $this->dispatchScenes($video, [$step]);
            } elseif ($scenesDone && $this->dispatchAssembly($step)) {
                $queued++;
            }
        }

        return $queued;
    }

    /**
     * Whether a job of the render step holds its unique lock ({@see RenderActivity::isQueued()}).
     */
    public function isQueued(PipelineStep $step): bool
    {
        return $this->activity->isQueued($step);
    }

    /**
     * The video's render steps (scenes and assembly).
     *
     * @return list<PipelineStep>
     */
    public function renderSteps(Video $video): array
    {
        return PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Render)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * pt_BR list of the steps that must be done before rendering and are not (e.g. «áudio (2 de 6)»).
     *
     * @return list<string>
     */
    public function unfinishedSteps(Video $video): array
    {
        $steps = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->whereIn('step', array_map(static fn (PipelineStepName $name): string => $name->value, self::REQUIRED_STEPS))
            ->get(['id', 'step', 'status']);

        $missing = [];

        if ($steps->where('step', PipelineStepName::Audio)->isEmpty()) {
            $missing[] = 'áudio (nenhuma cena produzida)';
        }

        foreach (self::REQUIRED_STEPS as $name) {
            $ofName = $steps->where('step', $name);
            $notDone = $ofName->filter(static fn (PipelineStep $step): bool => $step->status !== PipelineStepStatus::Done)->count();

            if ($notDone > 0) {
                $missing[] = sprintf('%s (%d de %d)', mb_strtolower($name->label()), $notDone, $ofName->count());
            }
        }

        return $missing;
    }

    private function scenesDone(Video $video): bool
    {
        $scenes = RenderSteps::sceneSteps($video);

        return $scenes !== [] && array_filter($scenes, static fn (PipelineStep $step): bool => $step->status !== PipelineStepStatus::Done) === [];
    }

    /**
     * The video's render step of a scene (or the assembly, `$sceneKey` null), created or reset to `pending`. The
     * step's last submitted job is kept: its next run attaches to it when the service still renders the same inputs.
     */
    private function reset(Video $video, ?string $sceneKey): PipelineStep
    {
        $step = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Render)
            ->where('scene_key', $sceneKey)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();

        if ($step === null) {
            return PipelineStep::query()->create([
                'video_id' => $video->getKey(),
                'step' => PipelineStepName::Render,
                'scene_key' => $sceneKey,
                'status' => PipelineStepStatus::Pending,
                'attempts' => 0,
                'estimated_cost_usd' => null,
            ]);
        }

        // Nothing of the video is rendering ({@see blockers()}): a lock left by a dead job would drop the dispatch.
        $this->releaseLock($step);
        RenderSteps::forgetState($step);
        $step->forceFill([
            'status' => PipelineStepStatus::Pending,
            'error' => null,
            'started_at' => null,
            'finished_at' => null,
        ])->save();

        return $step;
    }

    /**
     * Queues a {@see RenderScene} per step not queued yet. When the queue refuses a push, the steps not queued are
     * marked `failed` with {@see VideoProduction::QUEUE_UNAVAILABLE} («Retomar» queues them later).
     *
     * @param  list<PipelineStep>  $steps
     *
     * @throws RenderDispatchFailed
     */
    private function dispatchScenes(Video $video, array $steps): int
    {
        $queued = 0;

        foreach ($steps as $index => $step) {
            if ($this->isQueued($step)) {
                continue;
            }

            try {
                RenderScene::dispatch((string) $step->getKey());
                $queued++;
            } catch (Throwable $exception) {
                Log::error('«Renderizar»: a fila recusou os jobs de render.', ['video_id' => $video->getKey(), 'exception' => $exception]);
                $failed = $this->markQueueUnavailable(array_slice($steps, $index));

                throw new RenderDispatchFailed($video, $failed, $exception);
            }
        }

        return $queued;
    }

    private function dispatchAssembly(PipelineStep $step): bool
    {
        if ($this->isQueued($step)) {
            return false;
        }

        AssembleVideo::dispatch((string) $step->getKey());

        return true;
    }

    /**
     * @param  list<PipelineStep>  $steps
     */
    private function markQueueUnavailable(array $steps): int
    {
        $failed = 0;

        foreach ($steps as $step) {
            try {
                $this->releaseLock($step);
            } catch (Throwable $exception) {
                report($exception);
            }

            $failed += PipelineStep::query()
                ->whereKey($step->getKey())
                ->where('status', PipelineStepStatus::Pending->value)
                ->update(['status' => PipelineStepStatus::Failed->value, 'error' => VideoProduction::QUEUE_UNAVAILABLE, 'finished_at' => now()]);
        }

        return $failed;
    }

    private function releaseLock(PipelineStep $step): void
    {
        (new UniqueLock(app(CacheRepository::class)))->release(RenderActivity::job($step));
    }
}
