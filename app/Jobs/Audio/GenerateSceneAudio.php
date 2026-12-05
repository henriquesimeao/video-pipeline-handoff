<?php

declare(strict_types=1);

namespace App\Jobs\Audio;

use App\Domain\Audio\AudioErrorMessage;
use App\Domain\Audio\ElevenLabs\ElevenLabsException;
use App\Domain\Audio\ElevenLabs\ElevenLabsRateLimited;
use App\Domain\Audio\SceneAudioGenerator;
use App\Enums\PipelineStepStatus;
use App\Models\PipelineStep;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Audio of one scene (one `audio` pipeline step), on queue `audio`. The work is done by {@see SceneAudioGenerator}.
 *
 * Retries only {@see ElevenLabsException::isRetryable()} failures (429, 5xx, 408/425, connection), at most 5 attempts,
 * by releasing the job back to the queue after 10/30/60/120 s — or after the `Retry-After` of a 429 when given.
 * A non-retryable error or the last attempt marks the step `failed` and the job ends normally, so the next scenes of
 * a chain still run. Any other exception fails the job at once (no retry) and the step with it.
 *
 * Unique per step id, so the same step is never queued twice.
 */
final class GenerateSceneAudio implements ShouldBeUnique, ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable;

    public const string QUEUE = 'audio';

    /** Delay before attempt n + 1, in seconds (index n − 1). */
    public const array BACKOFF_SECONDS = [10, 30, 60, 120];

    /** Longest wait honoured from a `Retry-After` header. */
    public const int MAX_RETRY_AFTER_SECONDS = 600;

    /** Wait before trying again when the quota lock stayed busy. */
    public const int LOCK_BUSY_DELAY_SECONDS = 10;

    public int $tries = 5;

    /** The HTTP timeout is 120 s. */
    public int $timeout = 180;

    /** A stale unique lock (crashed worker) expires after one hour. */
    public int $uniqueFor = 3_600;

    public function __construct(public string $stepId, public bool $force = false)
    {
        $this->onQueue(self::QUEUE);
    }

    public function uniqueId(): string
    {
        return $this->stepId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return self::BACKOFF_SECONDS;
    }

    public function handle(SceneAudioGenerator $generator): void
    {
        if ($this->batch()?->cancelled() === true) {
            return;
        }

        $step = PipelineStep::query()->find($this->stepId);
        if ($step === null || $step->status === PipelineStepStatus::Done) {
            return;
        }

        try {
            $generator->generate($step, $this->force);
        } catch (ElevenLabsException $exception) {
            if ($exception->isRetryable() && $this->attempts() < $this->tries) {
                $delay = $this->retryDelay($exception);
                $generator->retrying($step, $exception, $this->attempts(), $delay);
                $this->release($delay);

                return;
            }

            $generator->fail($step, AudioErrorMessage::forElevenLabs($exception, $this->attempts()));
        } catch (LockTimeoutException $exception) {
            if ($this->attempts() < $this->tries) {
                $this->release(self::LOCK_BUSY_DELAY_SECONDS);

                return;
            }

            $generator->fail($step, AudioErrorMessage::unexpected($exception));
        } catch (Throwable $exception) {
            $generator->fail($step, AudioErrorMessage::unexpected($exception));
            $this->fail($exception);
        }
    }

    /**
     * Called by the queue when the job fails (unexpected exception, timeout, too many attempts).
     */
    public function failed(?Throwable $exception): void
    {
        $step = PipelineStep::query()->find($this->stepId);

        if ($step === null || $step->status === PipelineStepStatus::Done) {
            return;
        }

        app(SceneAudioGenerator::class)->fail(
            $step,
            $exception === null ? 'Erro inesperado ao gerar o áudio desta cena.' : AudioErrorMessage::unexpected($exception),
        );
    }

    private function retryDelay(ElevenLabsException $exception): int
    {
        if ($exception instanceof ElevenLabsRateLimited && $exception->retryAfterSeconds !== null) {
            return max(1, min(self::MAX_RETRY_AFTER_SECONDS, $exception->retryAfterSeconds));
        }

        return self::BACKOFF_SECONDS[min(max(0, $this->attempts() - 1), count(self::BACKOFF_SECONDS) - 1)];
    }
}
