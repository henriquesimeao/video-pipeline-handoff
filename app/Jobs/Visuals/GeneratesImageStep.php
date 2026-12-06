<?php

declare(strict_types=1);

namespace App\Jobs\Visuals;

use App\Domain\Visuals\Gemini\GeminiBlocked;
use App\Domain\Visuals\Gemini\GeminiException;
use App\Domain\Visuals\ImageStepGenerator;
use App\Domain\Visuals\SceneImageMarkers;
use App\Enums\PipelineStepStatus;
use App\Models\PipelineStep;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * The Gemini image of one pipeline step, on queue `visual`: a scene image ({@see GenerateSceneImage}) or the thumbnail
 * art ({@see GenerateThumbnailArt}). The work is done by the step's {@see ImageStepGenerator}.
 *
 * Retries only {@see GeminiException::isRetryable()} failures (429, 5xx, 408/425, connection, and one unusable 2xx
 * answer), at most 5 attempts, by releasing the job back to the queue after 10/30/60/120 s — or after the wait the
 * API asked for (`Retry-After` or `RetryInfo.retryDelay`) when given. A refusal ({@see GeminiBlocked}), another
 * non-retryable error or the last attempt marks the step `failed` and the job ends normally, so the other jobs of a
 * batch still run. Any other exception fails the job at once (no retry) and the step with it.
 *
 * When another job holds the step (`running`, not stale), this one releases itself until the step turns stale and
 * then takes over, or finds it done; it never ends silently while the step is in flight.
 *
 * Not `ShouldBeUnique` (batches skip it, and a lingering lock would silently drop a dispatch): the step's queued
 * marker ({@see SceneImageMarkers}) keeps one job per step in the queue, and the atomic claim in the generator keeps
 * one paid call per step. The marker is refreshed on every release and removed when the job ends.
 */
abstract class GeneratesImageStep implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable;

    public const string QUEUE = 'visual';

    /** Delay before attempt n + 1, in seconds (index n − 1). */
    public const array BACKOFF_SECONDS = [10, 30, 60, 120];

    /** Longest wait honoured from `Retry-After` / `RetryInfo`. */
    public const int MAX_RETRY_AFTER_SECONDS = 600;

    /** The HTTP timeout is 120 s; below the Redis `retry_after` (240 s). */
    public const int TIMEOUT_SECONDS = 180;

    public int $tries = 5;

    public int $timeout = self::TIMEOUT_SECONDS;

    public function __construct(public string $stepId, public bool $force = false)
    {
        $this->onQueue(self::QUEUE);
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return self::BACKOFF_SECONDS;
    }

    /**
     * Called by the queue when the job fails (unexpected exception, timeout, too many attempts).
     */
    public function failed(?Throwable $exception): void
    {
        SceneImageMarkers::clearQueued($this->stepId);
        $step = PipelineStep::query()->find($this->stepId);

        if ($step === null || $step->status === PipelineStepStatus::Done) {
            return;
        }

        $generator = $this->generator();
        $generator->fail($step, $generator->unexpectedMessage($exception));
    }

    /**
     * The service that produces the step's image (used by {@see failed()}, outside `handle()`).
     */
    abstract protected function generator(): ImageStepGenerator;

    /**
     * Runs after the step became `done` in this job (nothing by default).
     */
    protected function afterDone(PipelineStep $step): void {}

    /**
     * Runs when the job starts and finds its step already `done` (e.g. a redelivered job; nothing by default).
     */
    protected function foundDone(PipelineStep $step): void {}

    protected function run(ImageStepGenerator $generator): void
    {
        if ($this->batch()?->cancelled() === true) {
            SceneImageMarkers::clearQueued($this->stepId);

            return;
        }

        $step = PipelineStep::query()->find($this->stepId);
        if ($step === null || $step->status === PipelineStepStatus::Done) {
            SceneImageMarkers::clearQueued($this->stepId);

            if ($step !== null) {
                $this->foundDone($step);
            }

            return;
        }

        try {
            $wait = $generator->generate($step, $this->force);

            if ($wait !== null) {
                $this->releaseFor($wait);

                return;
            }
        } catch (GeminiException $exception) {
            if ($exception->isRetryable() && $this->attempts() < $this->tries) {
                $delay = $this->retryDelay($exception);
                $generator->retrying($step, $exception, $this->attempts(), $delay);
                $this->releaseFor($delay);

                return;
            }

            $generator->fail($step, $generator->failureMessage($exception, $this->attempts()));
        } catch (Throwable $exception) {
            SceneImageMarkers::clearQueued($this->stepId);
            $generator->fail($step, $generator->unexpectedMessage($exception));
            $this->fail($exception);

            return;
        }

        SceneImageMarkers::clearQueued($this->stepId);

        $step->refresh();
        if ($step->status === PipelineStepStatus::Done) {
            $this->afterDone($step);
        }
    }

    private function releaseFor(int $seconds): void
    {
        SceneImageMarkers::refreshQueued($this->stepId);
        $this->release($seconds);
    }

    private function retryDelay(GeminiException $exception): int
    {
        if ($exception->retryAfterSeconds !== null) {
            return max(1, min(self::MAX_RETRY_AFTER_SECONDS, $exception->retryAfterSeconds));
        }

        return self::BACKOFF_SECONDS[min(max(0, $this->attempts() - 1), count(self::BACKOFF_SECONDS) - 1)];
    }
}
