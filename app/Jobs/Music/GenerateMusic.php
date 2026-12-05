<?php

declare(strict_types=1);

namespace App\Jobs\Music;

use App\Domain\Audio\ElevenLabs\ElevenLabsAccount;
use App\Domain\Audio\ElevenLabs\ElevenLabsException;
use App\Domain\Audio\ElevenLabs\ElevenLabsRateLimited;
use App\Domain\Audio\SceneAudioGenerator;
use App\Domain\Music\MusicErrorMessage;
use App\Domain\Music\MusicGenerator;
use App\Enums\PipelineStepStatus;
use App\Models\PipelineStep;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Background track of a video (its `music` step), on queue `music` of the `redis-long` connection (supervisor
 * `supervisor-music`, one process). The work is done by {@see MusicGenerator}.
 *
 * Time budget (aligned with the audio, T09b M2): up to {@see self::QUOTA_LOCK_WAIT_SECONDS} (20 s) waiting for the
 * quota lock (`quota:elevenlabs`, lifetime {@see SceneAudioGenerator::QUOTA_LOCK_SECONDS}, 30 s), the subscription
 * read inside it (≤ {@see ElevenLabsAccount::JOB_TIMEOUT_SECONDS}, 10 s), then the compose call
 * (`pipeline.music.timeout`, 300 s) and the writes (a few s) ≈ 335 s — below {@see self::TIMEOUT_SECONDS}
 * (600 s, the supervisor's timeout). A `running` step older than {@see self::STALE_RUNNING_SECONDS} (timeout + 30 s)
 * is a dead attempt; the connection's `retry_after` (660 s) is above it, so a job redelivered after a crash finds its
 * step stale and takes over.
 *
 * When the default queue connection is not Redis (tests run `sync`), the job stays on the default connection.
 *
 * Retries only {@see ElevenLabsException::isRetryable()} failures (429, 5xx, 408/425, connection), at most 5 attempts,
 * by releasing the job back to the queue after 10/30/60/120 s — or after the `Retry-After` of a 429 when given.
 * A non-retryable error or the last attempt marks the step `failed` and the job ends normally. Any other exception
 * fails the job at once (no retry) and the step with it.
 *
 * Unique per step id, so the same step is never queued twice; a duplicate that runs anyway finds the step in flight
 * (or done) and does not call again.
 */
final class GenerateMusic implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const string QUEUE = 'music';

    public const string CONNECTION = 'redis-long';

    /** Worker timeout of one attempt (equal to the `supervisor-music` timeout). */
    public const int TIMEOUT_SECONDS = 600;

    /** A `running` music step older than this is a dead attempt (below the `redis-long` `retry_after`). */
    public const int STALE_RUNNING_SECONDS = self::TIMEOUT_SECONDS + 30;

    /** Longest wait for the shared quota lock (`quota:elevenlabs`), as the audio. */
    public const int QUOTA_LOCK_WAIT_SECONDS = SceneAudioGenerator::QUOTA_LOCK_WAIT_SECONDS;

    /** Delay before attempt n + 1, in seconds (index n − 1). */
    public const array BACKOFF_SECONDS = [10, 30, 60, 120];

    /** Longest wait honoured from a `Retry-After` header. */
    public const int MAX_RETRY_AFTER_SECONDS = 600;

    /** Wait before trying again when the quota lock stayed busy. */
    public const int LOCK_BUSY_DELAY_SECONDS = 10;

    public int $tries = 5;

    public int $timeout = self::TIMEOUT_SECONDS;

    /** A stale unique lock (crashed worker) expires after one hour. */
    public int $uniqueFor = 3_600;

    /**
     * @param  bool  $force  «Refazer trilha»: never reuse, always generate a new track (also when the step's redo
     *                       marker is set, {@see MusicGenerator::markRedo()})
     */
    public function __construct(public string $stepId, public bool $force = false)
    {
        $this->onQueue(self::QUEUE);

        $default = config('queue.default');
        if (is_string($default) && config("queue.connections.{$default}.driver") === 'redis') {
            $this->onConnection(self::CONNECTION);
        }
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

    public function handle(MusicGenerator $generator): void
    {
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

            $generator->fail($step, MusicErrorMessage::forElevenLabs($exception, $this->attempts()));
        } catch (LockTimeoutException $exception) {
            if ($this->attempts() < $this->tries) {
                $this->release(self::LOCK_BUSY_DELAY_SECONDS);

                return;
            }

            $generator->fail($step, MusicErrorMessage::unexpected($exception));
        } catch (Throwable $exception) {
            $generator->fail($step, MusicErrorMessage::unexpected($exception));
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

        app(MusicGenerator::class)->fail(
            $step,
            $exception === null ? 'Erro inesperado ao gerar a trilha musical.' : MusicErrorMessage::unexpected($exception),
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
