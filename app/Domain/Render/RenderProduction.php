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
use App\Models\Asset;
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
 * The render of a video, as driven from the panel (decisions 86, 90–92, 102):
 *
 * - «Renderizar» ({@see start()}): allowed when every `audio`, `visual`, `music` (when the video has one) and
 *   `captions` step is `done`, no render of the video is running, the video is not approved or published, the
 *   renderer answers `/health` (cached, {@see RendererHealthCheck}) with the version of the video's engine
 *   (`videos.renderer`: HyperFrames or Remotion) and the video is a long video ({@see blockers()}). Creates (or
 *   resets: steps are never deleted) one `render` step per scene and one for the assembly, the video back to
 *   `producing`, then queues a {@see RenderScene} per scene. Scenes whose input hash already has a render file are
 *   reused by their job (no render); «Renderizar de novo» therefore renders only what changed, then the assembly;
 * - «Renderizar também com {outro motor}» ({@see startComparison()}, decision 102): the same rules for the other
 *   engine, plus an official final that is up to date. Creates or resets the `render_compare` steps, which run the same
 *   jobs with the other engine and end in a comparison final ({@see RenderAssets::KIND_COMPARISON}). It never changes
 *   the video status, the official final or {@see Video::canUpload()};
 * - «Tornar oficial» ({@see makeOfficial()}): the comparison engine becomes `videos.renderer` and the two finals swap
 *   their kind, in one transaction; a `producing` video whose new final is up to date goes to `review`. Refused while
 *   a render or comparison step is not final, or when the comparison is out of date ({@see officialBlockers()});
 * - {@see completeIfReady()}: when every scene step of a render (official or comparison) is `done` (under a lock per
 *   video), queues its {@see AssembleVideo} once;
 * - while a render is under way ({@see isInProgress()}, official or comparison), the audio, image and music of the
 *   video cannot be redone ({@see RenderActivity::assertIdle()});
 * - {@see finalIsStale()}: the final video no longer matches the current scenes or narration (an input changed after
 *   the render). The page says so and {@see Video::canUpload()} is false; the status is not changed;
 * - queue failures as in T14d: render steps (both names) no job will pick up are part of {@see stuckSteps()} and
 *   «Retomar» queues them again ({@see requeueStuck()}); steps the queue refused at the start are `failed` with
 *   {@see VideoProduction::QUEUE_UNAVAILABLE}.
 */
final readonly class RenderProduction
{
    public const string HEALTH_CACHE_KEY = RendererHealthCheck::CACHE_KEY;

    public const int HEALTH_CACHE_SECONDS = RendererHealthCheck::CACHE_SECONDS;

    public const int LOCK_SECONDS = 30;

    public const int LOCK_WAIT_SECONDS = 10;

    public const string APPROVED_BLOCKER = 'Vídeo já aprovado: o render não pode mais ser refeito.';

    public const string STALE_COMPARISON_BLOCKER = 'O vídeo final está desatualizado: use «Renderizar de novo» antes de comparar.';

    public const string UNFINISHED_RENDER_BLOCKER = 'Termine ou refaça o render antes de trocar o renderizador.';

    public const string STALE_COMPARISON = 'Comparação desatualizada: o vídeo de comparação não corresponde mais às cenas ou à narração atuais; use «Renderizar também com…» de novo.';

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
     * The engine a comparison renders with: the one the video does not use (decision 102).
     */
    public static function comparisonEngine(Video $video): RendererName
    {
        return $video->renderer->other();
    }

    /**
     * Why rendering with the engine (null = the video's) is not possible now (pt_BR); empty when it is. The
     * renderer's health is read last (cached), only when nothing else blocks.
     *
     * @return list<string>
     */
    public function blockers(Video $video, ?RendererName $engine = null): array
    {
        $engine ??= $video->renderer;
        $reasons = [];

        if (in_array($video->status, [VideoStatus::Approved, VideoStatus::Published], true)) {
            $reasons[] = self::APPROVED_BLOCKER;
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
            $problem = $this->healthCheck->engineProblem($engine);

            if ($problem !== null) {
                $reasons[] = $problem;
            }
        }

        return $reasons;
    }

    /**
     * Why «Renderizar também com {outro motor}» is not possible now (pt_BR); empty when it is: the rules of
     * {@see blockers()} for the other engine, plus an official final that exists and is up to date (a fair comparison
     * renders the same inputs).
     *
     * @return list<string>
     */
    public function comparisonBlockers(Video $video): array
    {
        $reasons = $this->blockers($video, self::comparisonEngine($video));

        if ($this->assets->final($video) === null) {
            $reasons[] = sprintf('Renderize o vídeo com o %s antes de comparar.', $video->renderer->label());
        } elseif ($reasons === [] && $this->finalIsStale($video)) {
            $reasons[] = self::STALE_COMPARISON_BLOCKER;
        }

        return $reasons;
    }

    /**
     * The renderer's `/health`, cached ({@see RendererHealthCheck}).
     *
     * @return array{ok: bool, reachable: bool, problem: string|null, hyperframes: string|null, ffmpeg: string|null, chromium: string|null, remotion: string|null, remotion_bundle: string|null, clip_fit: string|null, dotlottie: string|null}
     */
    public function health(): array
    {
        return $this->healthCheck->current();
    }

    /**
     * Numbers of the «Renderizar» (or comparison) confirmation for the engine (null = the video's).
     *
     * @throws ScenePlanException
     */
    public function plan(Video $video, ?RendererName $engine = null): RenderPlan
    {
        $scenes = $this->planner->plan($video, null, $engine);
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
     * «Renderizar» / «Renderizar de novo» with the video's engine. Serialised per video (double click → refused).
     *
     * @return int number of scene jobs queued
     *
     * @throws RenderBlocked when {@see blockers()} is not empty or the scenes cannot be planned (nothing changed)
     * @throws RenderDispatchFailed when the queue refused the jobs after the steps were reset
     */
    public function start(Video $video): int
    {
        return $this->launch($video, PipelineStepName::Render);
    }

    /**
     * «Renderizar também com {outro motor}» (decision 102): the `render_compare` steps, with the other engine. The
     * video status is not changed.
     *
     * @return int number of scene jobs queued
     *
     * @throws RenderBlocked when {@see comparisonBlockers()} is not empty or the scenes cannot be planned
     * @throws RenderDispatchFailed when the queue refused the jobs after the steps were reset
     */
    public function startComparison(Video $video): int
    {
        return $this->launch($video, PipelineStepName::RenderCompare);
    }

    /**
     * «Tornar oficial» (decision 102): `videos.renderer` becomes the comparison's engine and the two finals swap their
     * kind (the comparison becomes the final, the final the comparison), in one transaction. The rules of the final
     * apply to the new one at once ({@see finalIsStale()}, {@see Video::canUpload()}); a `producing` video whose new final
     * is up to date goes to `review` (T16c L4), any other status is kept.
     *
     * @return RendererName the new engine of the video
     *
     * @throws RenderBlocked when {@see officialBlockers()} is not empty, or another start/swap of the video holds the lock
     */
    public function makeOfficial(Video $video): RendererName
    {
        $lock = Cache::lock(self::startLockKey((string) $video->getKey()), self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw RenderBlocked::alreadyStarting();
        }

        try {
            $video->refresh();
            $blockers = $this->officialBlockers($video);
            if ($blockers !== []) {
                throw new RenderBlocked($blockers);
            }

            return DB::transaction(function () use ($video): RendererName {
                $final = $this->assets->final($video);
                $comparison = $this->assets->comparison($video);

                if ($final === null || $comparison === null) {
                    throw new RenderBlocked(['Não há vídeo de comparação para tornar oficial.']);
                }

                $engine = RenderAssets::engine($comparison);
                $this->assets->swapFinals($final, $comparison);
                $video->forceFill(['renderer' => $engine])->save();

                // T16c L4: a video left `producing` by a failed «Renderizar de novo» gets its up-to-date final now.
                if ($video->status === VideoStatus::Producing && ! $this->finalIsStale($video, $comparison->refresh())) {
                    $video->forceFill(['status' => VideoStatus::Review])->save();
                }

                return $engine;
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Why «Tornar oficial» is not possible now (pt_BR); empty when it is: the video is approved, there is no
     * comparison, a render or comparison step is not final (T16c M1: `pending`, `running`, or failed because the queue
     * refused it — a step that could still run with the old engine), or the comparison is out of date (T16c L2).
     *
     * @return list<string>
     */
    public function officialBlockers(Video $video): array
    {
        $reasons = [];

        if (in_array($video->status, [VideoStatus::Approved, VideoStatus::Published], true)) {
            $reasons[] = 'Vídeo já aprovado: o renderizador oficial não pode mais mudar.';
        }

        $comparison = $this->assets->comparison($video);
        if ($comparison === null || $this->assets->final($video) === null) {
            $reasons[] = 'Não há vídeo de comparação para tornar oficial.';
        }

        if ($this->hasUnfinishedRenderSteps($video)) {
            $reasons[] = self::UNFINISHED_RENDER_BLOCKER;
        } elseif ($reasons === [] && $comparison !== null && $this->finalIsStale($video, $comparison)) {
            $reasons[] = self::STALE_COMPARISON;
        }

        return $reasons;
    }

    /**
     * Whether a `render` or `render_compare` step of the video is not final: `pending`, `running`, or failed with
     * {@see VideoProduction::QUEUE_UNAVAILABLE} («Retomar» would queue it again).
     */
    public function hasUnfinishedRenderSteps(Video $video): bool
    {
        foreach ($this->renderSteps($video) as $step) {
            if (in_array($step->status, [PipelineStepStatus::Pending, PipelineStepStatus::Running], true) || VideoProduction::isQueueUnavailable($step)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the video's comparison final no longer matches its inputs ({@see finalIsStale()} for that asset);
     * false without a comparison.
     */
    public function comparisonIsStale(Video $video): bool
    {
        $comparison = $this->assets->comparison($video);

        return $comparison !== null && $this->finalIsStale($video, $comparison);
    }

    /**
     * When every scene step of the render (`render` or `render_compare`) is `done`: queues its assembly once (under a
     * lock per video; a job already queued for it is never queued twice).
     *
     * @return bool whether the assembly was queued by this call
     *
     * @throws LockTimeoutException when another completion of the video holds the lock for too long
     */
    public function completeIfReady(Video $video, PipelineStepName $name = PipelineStepName::Render): bool
    {
        return Cache::lock(self::completionLockKey((string) $video->getKey()), self::LOCK_SECONDS)->block(
            self::LOCK_WAIT_SECONDS,
            function () use ($video, $name): bool {
                $assembly = RenderSteps::assemblyStep($video, $name);

                if ($assembly === null || $assembly->status !== PipelineStepStatus::Pending || ! $this->scenesDone($video, $name)) {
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
     * Whether a final render of the video no longer matches its inputs (T14f H1): a scene's input hash, planned for the
     * final's engine (`meta.engine`), differs from the one it was assembled with (`meta.scene_hashes`), a scene cannot
     * be planned any more, or the narration file changed (`meta.narration_sha256` vs the narration asset's checksum).
     * `$final` is the official final by default; any final works (the comparison, T16c L2). False when there is no
     * final video. A final without those facts (rendered before they were stored) counts as stale. When the renderer
     * is down, the engine version the final was rendered with (`meta.engine_build`) is used for the comparison.
     */
    public function finalIsStale(Video $video, ?Asset $final = null): bool
    {
        $final ??= $this->assets->final($video);

        if ($final === null) {
            return false;
        }

        $meta = RenderAssets::meta($final);
        $hashes = $meta['scene_hashes'] ?? null;
        $narrationSha = $meta['narration_sha256'] ?? null;

        if (! is_array($hashes) || $hashes === [] || ! is_string($narrationSha)) {
            return true;
        }

        $engine = RenderAssets::engine($final);
        $stored = $meta['engine_build'] ?? $meta['engine_version'] ?? ($engine === RendererName::HyperFrames ? ($meta['hyperframes'] ?? null) : null);
        $version = $this->healthCheck->engineVersion($engine) ?? (is_string($stored) ? $stored : null);

        try {
            $current = $this->planner->hashes($video, $version, $engine);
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
     * Render steps (official and comparison) no job will pick up: failed with {@see VideoProduction::QUEUE_UNAVAILABLE},
     * a scene step `pending`/`running` whose job is gone, or an assembly `pending`/`running` without a job once every
     * scene of its render is done.
     *
     * @return list<PipelineStep>
     */
    public function stuckSteps(Video $video): array
    {
        $scenesDone = [];
        foreach (RenderSteps::NAMES as $name) {
            $scenesDone[$name->value] = $this->scenesDone($video, $name);
        }

        return array_values(array_filter($this->renderSteps($video), function (PipelineStep $step) use ($scenesDone): bool {
            if (VideoProduction::isQueueUnavailable($step)) {
                return true;
            }

            if (! in_array($step->status, [PipelineStepStatus::Pending, PipelineStepStatus::Running], true) || $this->isQueued($step)) {
                return false;
            }

            return $step->scene_key !== null || $scenesDone[$step->step->value];
        }));
    }

    /**
     * «Retomar» for the render: steps failed with {@see VideoProduction::QUEUE_UNAVAILABLE} back to `pending`, then
     * a job for every stuck scene step and, when every scene of its render is done, the assembly.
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

        foreach ($this->stuckSteps($video) as $step) {
            if ($step->scene_key !== null) {
                $queued += $this->dispatchScenes($video, [$step]);
            } elseif ($this->scenesDone($video, $step->step) && $this->dispatchAssembly($step)) {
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
     * The video's render steps (scenes and assembly) of one render, or of both when `$name` is null.
     *
     * @return list<PipelineStep>
     */
    public function renderSteps(Video $video, ?PipelineStepName $name = null): array
    {
        $names = $name === null ? RenderSteps::NAMES : [$name];

        return PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->whereIn('step', array_map(static fn (PipelineStepName $step): string => $step->value, $names))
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

    /**
     * Starts the render of one kind: the steps of `$name` (created or reset), with its engine.
     *
     * @throws RenderBlocked
     * @throws RenderDispatchFailed
     */
    private function launch(Video $video, PipelineStepName $name): int
    {
        $lock = Cache::lock(self::startLockKey((string) $video->getKey()), self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw RenderBlocked::alreadyStarting();
        }

        try {
            $video->refresh();
            $comparison = $name === PipelineStepName::RenderCompare;
            $blockers = $comparison ? $this->comparisonBlockers($video) : $this->blockers($video);
            if ($blockers !== []) {
                throw new RenderBlocked($blockers);
            }

            try {
                $plan = $this->plan($video, $comparison ? self::comparisonEngine($video) : null);
            } catch (ScenePlanException $exception) {
                throw new RenderBlocked([$exception->getMessage()]);
            }

            $steps = DB::transaction(function () use ($video, $plan, $name, $comparison): array {
                $steps = [];
                foreach ($plan->scenes as $scene) {
                    $steps[] = $this->reset($video, $scene->sceneId, $name);
                }
                $this->reset($video, null, $name);

                if (! $comparison) {
                    $video->refresh();
                    if ($video->status !== VideoStatus::Producing) {
                        $video->forceFill(['status' => VideoStatus::Producing])->save();
                    }
                }

                return $steps;
            });

            return $this->dispatchScenes($video, $steps);
        } finally {
            $lock->release();
        }
    }

    private function scenesDone(Video $video, PipelineStepName $name): bool
    {
        $scenes = RenderSteps::sceneSteps($video, $name);

        return $scenes !== [] && array_filter($scenes, static fn (PipelineStep $step): bool => $step->status !== PipelineStepStatus::Done) === [];
    }

    /**
     * The video's step of `$name` of a scene (or the assembly, `$sceneKey` null), created or reset to `pending`. The
     * step's last submitted job is kept: its next run attaches to it when the service still renders the same inputs.
     */
    private function reset(Video $video, ?string $sceneKey, PipelineStepName $name): PipelineStep
    {
        $step = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', $name)
            ->where('scene_key', $sceneKey)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();

        if ($step === null) {
            return PipelineStep::query()->create([
                'video_id' => $video->getKey(),
                'step' => $name,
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
