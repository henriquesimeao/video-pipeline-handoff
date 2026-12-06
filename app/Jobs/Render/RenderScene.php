<?php

declare(strict_types=1);

namespace App\Jobs\Render;

use App\Domain\Render\RenderErrorMessage;
use App\Domain\Render\RenderProduction;
use App\Domain\Render\RenderSteps;
use App\Domain\Render\SceneRenderRunner;
use App\Enums\PipelineStepStatus;
use App\Models\PipelineStep;
use App\Models\Video;
use DateTimeInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Render of one scene (its `render` or `render_compare` step), on queue `render` (supervisor `supervisor-render`, 1
 * process). The work is
 * done by {@see SceneRenderRunner}: each run submits the scene or reads its status once, then the job releases itself
 * for the next poll ({@see RenderSteps::pollSeconds()}) — it never blocks while the service renders, so one worker
 * serves every scene and video.
 *
 * Deadlines ({@see RenderSteps}): the runner fails the step after {@see RenderSteps::maxWaitSeconds()} of running in
 * the service or {@see RenderSteps::maxQueueWaitSeconds()} queued there; the queue keeps the job until
 * {@see retryUntil()} (both plus half an hour), whatever the number of releases. When the scene is done, the video's
 * assembly is queued once all scenes are ({@see RenderProduction::completeIfReady()}).
 *
 * Unique per step for longer than the deadline: a dispatch while one is queued is dropped (the callers check first,
 * {@see RenderProduction::isQueued()}). An unexpected exception fails the step and the job at once.
 */
final class RenderScene implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const string QUEUE = 'render';

    /** Worker timeout of one run (equal to the supervisor's). */
    public int $timeout = 120;

    public int $uniqueFor;

    public function __construct(public string $stepId)
    {
        $this->onQueue(self::QUEUE);
        $this->uniqueFor = RenderSteps::jobLifetimeSeconds();
    }

    public function uniqueId(): string
    {
        return $this->stepId;
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addSeconds(RenderSteps::retryUntilSeconds());
    }

    public function handle(SceneRenderRunner $runner, RenderProduction $production): void
    {
        $step = PipelineStep::query()->find($this->stepId);
        if ($step === null) {
            return;
        }

        try {
            $delay = $runner->run($step);

            if ($delay !== null) {
                $this->release($delay);

                return;
            }

            $step->refresh();
            $video = Video::query()->find($step->video_id);

            if ($video !== null && $step->status === PipelineStepStatus::Done) {
                $production->completeIfReady($video, $step->step);
            }
        } catch (LockTimeoutException) {
            // The completion lock stayed busy: the next run finds the step done and tries the completion again.
            $this->release(RenderSteps::pollSeconds());
        } catch (Throwable $exception) {
            $this->markFailed($exception);
            $this->fail($exception);
        }
    }

    /**
     * Called by the queue when the job fails (unexpected exception, timeout, deadline passed).
     */
    public function failed(?Throwable $exception): void
    {
        $this->markFailed($exception);
    }

    private function markFailed(?Throwable $exception): void
    {
        $step = PipelineStep::query()->find($this->stepId);

        if ($step === null || in_array($step->status, [PipelineStepStatus::Done, PipelineStepStatus::Failed], true)) {
            return;
        }

        RenderSteps::fail($step, $exception === null
            ? SceneRenderRunner::what($step).': o job terminou sem resposta do renderer.'
            : RenderErrorMessage::unexpected(SceneRenderRunner::what($step), $exception));
    }
}
