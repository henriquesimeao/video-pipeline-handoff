<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Enums\PipelineStepStatus;
use App\Enums\Renderer as RendererName;
use App\Jobs\Render\RenderScene;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * One attempt of a scene's render step, as run by {@see RenderScene} (decisions 92, 102). Never waits for the render:
 * it submits or reads the status once and says when to look again.
 *
 * The step renders with its engine ({@see RenderSteps::engineFor()}): the video's renderer for a `render` step, the
 * other one for a `render_compare` step (the side-by-side comparison), through that engine's adapter
 * ({@see RendererFactory}). The engine is pinned per run (T16c M1): polling and storing use the engine of the
 * submitted state; a state whose engine is not the one the step expects now (the video's renderer changed meanwhile)
 * is dropped and the scene planned again, so a render of one engine is never stored as the other's.
 *
 * - `pending`: the step is claimed (`running`, attempts + 1); only that scene is planned for the engine
 *   ({@see ScenePlanner::planScene()}). Then, in order:
 *   1. the video's own render of the scene with that engine has the same input hash and its file is on disk → the
 *      step is `done`, the asset is kept as it is (T14f L1);
 *   2. a scene render with the same input hash exists (any video of the channel; the hash has the engine) → this
 *      video gets an asset pointing to it and the step is `done` (no render);
 *   3. the step's last submitted job (kept past a failure of the step) has the same input hash and the service still
 *      has it queued, running or done → the step attaches to it (T14f M2: there is no cancel endpoint, so a second job
 *      would only queue behind the first);
 *   4. otherwise the composition folder is written ({@see SceneCompositionWriter}) and submitted with a new id
 *      ({@see RenderSteps::sceneRenderId()}: per step and attempt) — idempotent, so a repeated submit only reads the status;
 * - `running`: the status of the submitted job is read. Done → `render` asset (`meta.engine`, `render_seconds` from
 *   the service's `started_at` to `finished_at`, or the step's start to now when the service did not send them) + step
 *   `done` in one transaction (the video's previous render of that scene and engine is replaced). Failed → step
 *   `failed` with the service's error (pt_BR by `error_code`, {@see RenderErrorMessage::failed()}) and the end of its
 *   log. Still queued → polls again, up to {@see RenderSteps::maxQueueWaitSeconds()} after the submit; running → up to
 *   {@see RenderSteps::maxWaitSeconds()} after the service's `started_at`;
 * - a retryable service error (5xx, connection) or an unknown engine version polls again later; a refused request
 *   (4xx) fails the step. A 503 `busy` at submit (every probe slot of a clip scene taken) polls again after its
 *   `Retry-After` ({@see RenderSteps::busySeconds()}), still inside the deadlines. A step that never got a status for
 *   longer than both deadlines fails.
 *
 * Render steps cost nothing: no ledger rows, no estimate.
 */
final readonly class SceneRenderRunner
{
    public function __construct(
        private ScenePlanner $planner,
        private SceneCompositionWriter $writer,
        private RenderAssets $assets,
        private RendererFactory $renderers,
    ) {}

    /**
     * @return int|null seconds until the next poll; null when the step is finished (or not this runner's)
     */
    public function run(PipelineStep $step): ?int
    {
        $step->refresh();

        if (! RenderSteps::isRenderStep($step) || $step->scene_key === null
            || ! in_array($step->status, [PipelineStepStatus::Pending, PipelineStepStatus::Running], true)) {
            return null;
        }

        $video = Video::query()->find($step->video_id);
        if ($video === null) {
            return null;
        }

        if ($step->status === PipelineStepStatus::Pending) {
            RenderSteps::forgetState($step);

            if (! RenderSteps::claim($step)) {
                return null;
            }
        }

        $what = self::what($step);
        // The engine is pinned per run (T16c M1): the expected one, which a cached state of another engine never
        // overrides — that state is dropped and the scene planned again.
        $expected = RenderSteps::engineFor($step, $video);
        $state = RenderSteps::stateFor($step, $expected);
        $engine = $state === null ? $expected : RenderSteps::stateEngine($state);
        $renderer = $this->renderers->for($engine);
        RenderSteps::rememberEngine($step, $engine);

        if (RenderSteps::pastHardDeadline($step)) {
            RenderSteps::fail($step, RenderErrorMessage::timedOut($what, RenderSteps::maxWaitSeconds()));

            return null;
        }

        try {
            if ($state === null) {
                $planned = $this->planner->planScene($video, (string) $step->scene_key, null, $engine);

                if ($planned === null) {
                    RenderSteps::fail($step, sprintf('A cena %s não existe na revisão deste vídeo.', $step->scene_key));

                    return null;
                }

                if ($this->keepOwn($video, $step, $planned)) {
                    return null;
                }

                $reusable = $this->assets->findReusable($planned->inputHash, $planned->sceneId);
                if ($reusable !== null) {
                    $this->reuse($video, $step, $reusable);

                    return null;
                }

                $status = $this->attach($renderer, $step, $planned) ?? $this->submit($renderer, $video, $step, $planned);
                $state = RenderSteps::state($step) ?? [];
            } else {
                try {
                    $status = $renderer->sceneStatus(RenderHandle::scene((string) $state['id']));
                } catch (RenderNotFound) {
                    // The service lost the job (its state folder was removed): submit again on the next poll.
                    RenderSteps::forgetState($step);
                    RenderSteps::forgetLast($step);

                    return 1;
                }
            }
        } catch (ScenePlanException $exception) {
            if ($exception->retryable) {
                return RenderSteps::ERROR_POLL_SECONDS;
            }

            RenderSteps::fail($step, $exception->getMessage());

            return null;
        } catch (RendererException $exception) {
            // 503 `busy` at submit (the submit-time probe of a `character_clip` render found every probe slot taken,
            // T18g): nothing was queued, so the step stays as it is and the job comes back after the service's
            // `Retry-After`, within the same deadlines (`pastHardDeadline()` is checked on every run). A 503 without
            // that header is a service that is restarting: the generic wait below.
            if ($exception->isBusy() && $exception->retryAfterSeconds !== null) {
                return RenderSteps::busySeconds($exception->retryAfterSeconds);
            }

            if ($exception->isRetryable()) {
                return RenderSteps::ERROR_POLL_SECONDS;
            }

            RenderSteps::fail($step, RenderErrorMessage::refused($what, $exception));

            return null;
        } catch (RuntimeException $exception) {
            RenderSteps::fail($step, RenderErrorMessage::unexpected($what, $exception));

            return null;
        }

        if ($status->isDone()) {
            $this->store($video, $step, $status, $engine);

            return null;
        }

        if ($status->isFailed()) {
            RenderSteps::forgetLast($step);
            RenderSteps::fail($step, RenderErrorMessage::failed($what, $status->error, $status->logTail, $status->errorCode));

            return null;
        }

        $overdue = RenderSteps::overdue($what, $status->isQueued(), $status->startedAt, $state);
        if ($overdue !== null) {
            RenderSteps::fail($step, $overdue);

            return null;
        }

        if ($status->progress !== null) {
            RenderSteps::putProgress($step, $status->progress);
        }

        return RenderSteps::pollSeconds();
    }

    public static function what(PipelineStep $step): string
    {
        return sprintf('Render da cena %s', $step->scene_key);
    }

    /**
     * The video's own render of the scene with the step's engine is still the right one: the step is done, nothing is
     * written (T14f L1).
     */
    private function keepOwn(Video $video, PipelineStep $step, PlannedScene $planned): bool
    {
        $own = $this->assets->scene($video, $planned->sceneId, $planned->engine);

        if ($own === null || $own->input_hash !== $planned->inputHash || RenderAssets::kind($own) !== RenderAssets::KIND_SCENE
            || ! RenderAssets::fileExists($own)) {
            return false;
        }

        $step->forceFill(['status' => PipelineStepStatus::Done, 'error' => null, 'finished_at' => now()])->save();
        RenderSteps::forgetState($step);
        RenderSteps::forgetLast($step);

        return true;
    }

    /**
     * The step's last submitted job, when it rendered the same inputs and the service still has it (queued, running
     * or done): polled from now on instead of submitting a new job.
     */
    private function attach(Renderer $renderer, PipelineStep $step, PlannedScene $planned): ?RenderStatus
    {
        $last = RenderSteps::lastSubmitted($step);

        if ($last === null || ($last['input_hash'] ?? null) !== $planned->inputHash || RenderSteps::stateEngine($last) !== $planned->engine) {
            return null;
        }

        try {
            $status = $renderer->sceneStatus(RenderHandle::scene((string) $last['id']));
        } catch (RenderNotFound) {
            RenderSteps::forgetLast($step);

            return null;
        }

        if ($status->isFailed()) {
            RenderSteps::forgetLast($step);

            return null;
        }

        // A new window to wait in the service's queue: the owner asked again.
        RenderSteps::putState($step, [...$last, 'submitted_at' => now()->getTimestamp(), 'attached' => true]);

        return $status;
    }

    private function submit(Renderer $renderer, Video $video, PipelineStep $step, PlannedScene $planned): RenderStatus
    {
        $composition = $this->writer->write(
            (string) $video->getKey(),
            $planned,
            RenderSteps::sceneRenderId($planned->inputHash, (string) $step->getKey(), $step->attempts),
        );

        $handle = $renderer->renderScene($composition);

        RenderSteps::putState($step, [
            'id' => $composition->id,
            'input_hash' => $planned->inputHash,
            'output' => $composition->output,
            'frames' => $planned->frames(),
            'fps' => $planned->fps,
            'template' => $planned->template,
            'engine' => $planned->engine->value,
        ]);

        return $handle->status instanceof RenderStatus ? $handle->status : $renderer->sceneStatus($handle);
    }

    private function reuse(Video $video, PipelineStep $step, Asset $source): void
    {
        $removed = DB::transaction(function () use ($video, $step, $source): array {
            $removed = $this->assets->attachReused($video, $step, $source);
            $step->forceFill(['status' => PipelineStepStatus::Done, 'error' => null, 'finished_at' => now()])->save();

            return $removed;
        });

        RenderSteps::forgetState($step);
        RenderSteps::forgetLast($step);
        $this->assets->deleteUnreferencedFiles($removed);
    }

    private function store(Video $video, PipelineStep $step, RenderStatus $status, RendererName $engine): void
    {
        $state = RenderSteps::state($step) ?? [];
        $output = $status->output ?? (is_string($state['output'] ?? null) ? $state['output'] : null);
        $disk = RenderAssets::disk();

        if ($output === null || ! $disk->exists($output)) {
            RenderSteps::forgetLast($step);
            RenderSteps::fail($step, sprintf('%s: o renderer terminou, mas o arquivo «%s» não está no volume de mídia.', self::what($step), $output ?? '—'));

            return;
        }

        $inputHash = is_string($state['input_hash'] ?? null) ? $state['input_hash'] : '';
        $meta = [
            'engine' => $engine->value,
            'frames' => is_int($state['frames'] ?? null) ? $state['frames'] : null,
            'fps' => is_int($state['fps'] ?? null) ? $state['fps'] : ScenePlanner::fps(),
            'duration_ms' => $status->durationMs,
            'size_bytes' => $status->sizeBytes ?? $disk->size($output),
            'template' => $state['template'] ?? null,
            'render_id' => $status->id,
            'render_seconds' => self::renderSeconds($step, $status),
            // The attempt of the step that produced this file (T16c M3): a later run that keeps it renders nothing.
            'render_attempt' => $step->attempts,
        ];
        $checksum = (string) hash_file('sha256', $disk->path($output));

        $removed = DB::transaction(function () use ($video, $step, $inputHash, $output, $checksum, $meta): array {
            $removed = $this->assets->attachScene($video, $step, (string) $step->scene_key, $inputHash, $output, $checksum, $meta);
            $step->forceFill(['status' => PipelineStepStatus::Done, 'error' => null, 'finished_at' => now()])->save();

            return $removed;
        });

        RenderSteps::forgetState($step);
        RenderSteps::forgetLast($step);
        $this->assets->deleteUnreferencedFiles($removed);
    }

    /**
     * How long the service took to render the scene: its `started_at` → `finished_at`; without them, the step's
     * start → now (includes the wait in the service's queue).
     */
    private static function renderSeconds(PipelineStep $step, RenderStatus $status): ?float
    {
        if ($status->startedAt !== null) {
            return RenderSteps::secondsBetween($status->startedAt, $status->finishedAt ?? CarbonImmutable::now());
        }

        $startedAt = $step->getAttribute('started_at');

        return RenderSteps::secondsBetween($startedAt instanceof DateTimeInterface ? $startedAt : null, CarbonImmutable::now());
    }
}
