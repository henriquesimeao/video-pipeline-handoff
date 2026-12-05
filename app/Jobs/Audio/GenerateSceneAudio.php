<?php

declare(strict_types=1);

namespace App\Jobs\Audio;

use App\Domain\Audio\AudioErrorMessage;
use App\Domain\Audio\AudioStepMarkers;
use App\Domain\Audio\ElevenLabs\ElevenLabsAccount;
use App\Domain\Audio\ElevenLabs\ElevenLabsException;
use App\Domain\Audio\ElevenLabs\ElevenLabsRateLimited;
use App\Domain\Audio\NarrationAssembler;
use App\Domain\Audio\SceneAudioGenerator;
use App\Domain\Audio\StepInFlight;
use App\Enums\PipelineStepStatus;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Audio of one scene (one `audio` pipeline step), on queue `audio`. The work is done by {@see SceneAudioGenerator};
 * when the step ends `done`, this job runs the video's completion ({@see NarrationAssembler}).
 *
 * Retries only {@see ElevenLabsException::isRetryable()} failures (429, 5xx, 408/425, connection), at most 5 attempts,
 * by releasing the job back to the queue after 10/30/60/120 s — or after the `Retry-After` of a 429 when given.
 * A non-retryable error, the last attempt or any unexpected exception marks the step `failed` and the job ends
 * normally (T09b H3): a chain never stops on a scene. A timeout does not fail the job ({@see self::$failOnTimeout}):
 * the queue hands it out again after `retry_after` and the in-flight guard makes it wait until the killed attempt is
 * stale; when the attempts run out, {@see failed()} marks the step and dispatches the rest of the chain.
 *
 * Another attempt of the same step calling now ({@see StepInFlight}) or a busy lock → the job is released and tries
 * again later; it never ends silently (T09b M1). Duplicates are kept out by {@see AudioStepMarkers} and that guard,
 * not by `ShouldBeUnique` (its lock silently drops a dispatch made while it is held, T09b L2).
 *
 * Time budget of one attempt (T09b M2): quota lock wait ≤ {@see SceneAudioGenerator::QUOTA_LOCK_WAIT_SECONDS} (20 s)
 * + subscription read ≤ {@see ElevenLabsAccount::JOB_TIMEOUT_SECONDS} (10 s) + synthesis ≤ 120 s
 * (`services.elevenlabs.timeout`) + files and transaction (a few s) + completion lock wait ≤
 * {@see NarrationAssembler::LOCK_WAIT_SECONDS} (20 s) + narration build (streamed, a few s) ≈ 175 s
 * < {@see self::$timeout} (200 s) < Redis `retry_after` (240 s) < {@see SceneAudioGenerator::staleRunningSeconds()}
 * (270 s).
 */
final class GenerateSceneAudio implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable;

    public const string QUEUE = 'audio';

    /** Delay before attempt n + 1, in seconds (index n − 1). */
    public const array BACKOFF_SECONDS = [10, 30, 60, 120];

    /** Longest wait honoured from a `Retry-After` header. */
    public const int MAX_RETRY_AFTER_SECONDS = 600;

    /** Wait before trying again when a lock stayed busy. */
    public const int LOCK_BUSY_DELAY_SECONDS = 10;

    public int $tries = 5;

    /** See the time budget in the class docblock; below the Redis `retry_after` (240 s). */
    public int $timeout = 200;

    /** A timed-out attempt is handed out again (and waits for the killed one to be stale), not failed. */
    public bool $failOnTimeout = false;

    /**
     * @param  string|null  $chainToken  token of the video's chain ({@see AudioStepMarkers::claimChain()}); its last
     *                                   job ends the chain
     */
    public function __construct(public string $stepId, public bool $force = false, public ?string $chainToken = null)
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

    public function handle(SceneAudioGenerator $generator, ?NarrationAssembler $narration = null, ?AudioStepMarkers $markers = null): void
    {
        $narration ??= app(NarrationAssembler::class);
        $markers ??= app(AudioStepMarkers::class);

        $step = PipelineStep::query()->find($this->stepId);

        if ($step === null || $this->batch()?->cancelled() === true) {
            $markers->release($this->stepId);
            $this->endChainIfLast($markers, $step?->video_id);

            return;
        }

        if ($step->status !== PipelineStepStatus::Done && ! $this->generate($generator, $markers, $step)) {
            return;
        }

        $markers->release($this->stepId);

        if ($step->refresh()->status === PipelineStepStatus::Done && ! $this->complete($narration, (string) $step->video_id)) {
            return;
        }

        $this->endChainIfLast($markers, (string) $step->video_id);
    }

    /**
     * Called by the queue when the job fails for good (attempts exhausted, also after timeouts). The step is marked
     * `failed` and the rest of the chain is dispatched (T09b H3).
     */
    public function failed(?Throwable $exception): void
    {
        $markers = app(AudioStepMarkers::class);
        $step = PipelineStep::query()->find($this->stepId);

        if ($step !== null && $step->status !== PipelineStepStatus::Done) {
            app(SceneAudioGenerator::class)->fail($step, AudioErrorMessage::jobFailed($exception, $this->timeout));
        }

        $markers->release($this->stepId);

        if ($this->chained !== []) {
            $this->dispatchNextJobInChain();

            return;
        }

        $this->endChainIfLast($markers, $step?->video_id);
    }

    /**
     * @return bool true when the step is handled (done, paused or failed); false when the job was released to wait
     */
    private function generate(SceneAudioGenerator $generator, AudioStepMarkers $markers, PipelineStep $step): bool
    {
        try {
            $generator->generate($step, $this->force);

            return true;
        } catch (ElevenLabsException $exception) {
            if ($exception->isRetryable() && $this->attempts() < $this->tries) {
                $delay = $this->retryDelay($exception);
                $generator->retrying($step, $exception, $this->attempts(), $delay);

                return $this->wait($markers, $delay);
            }

            $generator->fail($step, AudioErrorMessage::forElevenLabs($exception, $this->attempts()));
        } catch (StepInFlight $inFlight) {
            return $this->wait($markers, $inFlight->secondsUntilStale);
        } catch (LockTimeoutException $exception) {
            if ($this->attempts() < $this->tries) {
                return $this->wait($markers, self::LOCK_BUSY_DELAY_SECONDS);
            }

            $generator->fail($step, AudioErrorMessage::unexpected($exception));
        } catch (Throwable $exception) {
            report($exception);
            $generator->fail($step, AudioErrorMessage::unexpected($exception));
        }

        return true;
    }

    /**
     * Completion after a `done` step. A busy completion lock releases the job (the step stays `done`, so the next
     * attempt only runs completion); on the last attempt the problem is shown on the video, never on the scene.
     *
     * @return bool false when the job was released to wait
     */
    private function complete(NarrationAssembler $narration, string $videoId): bool
    {
        $video = Video::query()->find($videoId);

        if ($video === null) {
            return true;
        }

        try {
            $narration->completeIfReady($video);
        } catch (LockTimeoutException) {
            if ($this->attempts() < $this->tries) {
                $this->release(self::LOCK_BUSY_DELAY_SECONDS);

                return false;
            }

            $narration->recordProblem($video, 'A narração completa não foi montada: outra montagem deste vídeo demorou demais. '
                .'Use «Refazer áudio» numa cena para tentar de novo.');
        }

        return true;
    }

    private function wait(AudioStepMarkers $markers, int $delaySeconds): bool
    {
        $markers->keep($this->stepId);
        $this->release(max(1, $delaySeconds));

        return false;
    }

    private function endChainIfLast(AudioStepMarkers $markers, ?string $videoId): void
    {
        if ($this->chainToken !== null && $this->chained === [] && $videoId !== null) {
            $markers->endChain($videoId, $this->chainToken);
        }
    }

    private function retryDelay(ElevenLabsException $exception): int
    {
        if ($exception instanceof ElevenLabsRateLimited && $exception->retryAfterSeconds !== null) {
            return max(1, min(self::MAX_RETRY_AFTER_SECONDS, $exception->retryAfterSeconds));
        }

        return self::BACKOFF_SECONDS[min(max(0, $this->attempts() - 1), count(self::BACKOFF_SECONDS) - 1)];
    }
}
