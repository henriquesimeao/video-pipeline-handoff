<?php

declare(strict_types=1);

namespace App\Jobs\Captions;

use App\Domain\Captions\CaptionsFailed;
use App\Domain\Captions\StaleCaptionsRun;
use App\Domain\Captions\VideoCaptions;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Models\PipelineStep;
use App\Models\Video;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Builds the SRT, VTT and `words.json` captions of a video ({@see VideoCaptions}) and tracks them on the video's
 * `captions` step: `running` → `done`, or `failed` with a pt_BR message.
 *
 * Queueing:
 * - unique per video while waiting ({@see self::$uniqueFor}): a second dispatch is dropped while one is queued (it
 *   would read the same files). The lock is released when processing starts, so a dispatch made while a build runs
 *   (e.g. after «Refazer áudio») is queued and runs afterwards;
 * - {@see WithoutOverlapping} keeps two builds of a video from running together: the waiting one is released every
 *   {@see self::RELEASE_AFTER_SECONDS} s. It is retried by time, not by count ({@see self::retryUntil()}): the window
 *   is longer than a build can hold the lock ({@see self::$timeout}, and {@see self::LOCK_EXPIRES_AFTER_SECONDS} when
 *   the worker died), so a rebuild requested during a build is never lost;
 * - {@see self::$timeout} is below the Redis `retry_after` (240 s), so a job is never handed to a second worker while
 *   the first still runs it; a timeout fails the job ({@see self::$failOnTimeout}).
 *
 * Every run increments the step's `attempts` under a row lock and keeps that value as its run token. The swap of
 * the caption assets and the `done` mark happen in one transaction that first checks the token: a run overtaken by a
 * newer one (token changed) discards its files ({@see StaleCaptionsRun}) and never marks the step `done` nor `failed`.
 *
 * A missing or invalid alignment file, or a file that cannot be written, fails the step and the job at once (no
 * retry: the audio must be redone or the disk checked).
 */
final class BuildCaptions implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const int RELEASE_AFTER_SECONDS = 10;

    public const int LOCK_EXPIRES_AFTER_SECONDS = 120;

    public const int RETRY_WINDOW_SECONDS = 600;

    /**
     * Seconds the unique lock lasts while the job waits in the queue.
     */
    public int $uniqueFor = 600;

    /**
     * Unexpected exceptions allowed before the job fails.
     */
    public int $maxExceptions = 2;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $videoId)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return $this->videoId;
    }

    /**
     * Releases by {@see WithoutOverlapping} are retried until this moment, whatever their number.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addSeconds(self::RETRY_WINDOW_SECONDS);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("captions:{$this->videoId}"))
                ->releaseAfter(self::RELEASE_AFTER_SECONDS)
                ->expireAfter(self::LOCK_EXPIRES_AFTER_SECONDS),
        ];
    }

    public function handle(VideoCaptions $captions): void
    {
        $video = Video::query()->findOrFail($this->videoId);
        [$step, $runToken] = $this->startRun($video);

        try {
            $captions->build($video, $step, fn () => $this->finishRun($step, $runToken));
        } catch (StaleCaptionsRun) {
            return;
        } catch (CaptionsFailed $exception) {
            $this->markFailed($step, $exception->getMessage(), $runToken);
            $this->fail($exception);
        }
    }

    /**
     * Called by the queue when the job fails for good. Failures already written by {@see self::handle()} are kept.
     */
    public function failed(?Throwable $exception): void
    {
        if ($exception instanceof CaptionsFailed) {
            return;
        }

        $step = PipelineStep::query()
            ->where('video_id', $this->videoId)
            ->where('step', PipelineStepName::Captions)
            ->latest('created_at')
            ->orderByDesc('id')
            ->first();

        if ($step !== null && $step->status !== PipelineStepStatus::Done) {
            $this->markFailed($step, 'Falha inesperada ao gerar as legendas; veja o job com falha no Horizon e tente de novo.');
        }
    }

    /**
     * Marks the step `running` and takes the next run token (the new `attempts`), under a row lock.
     *
     * @return array{PipelineStep, int}
     */
    private function startRun(Video $video): array
    {
        return DB::transaction(function () use ($video): array {
            $step = $this->captionsStep($video);

            $step->fill([
                'status' => PipelineStepStatus::Running,
                'attempts' => $step->attempts + 1,
                'started_at' => now(),
                'finished_at' => null,
                'error' => null,
            ])->save();

            return [$step, $step->attempts];
        });
    }

    /**
     * Inside the swap transaction: marks the step `done`, unless a newer run started.
     *
     * @throws StaleCaptionsRun
     */
    private function finishRun(PipelineStep $step, int $runToken): void
    {
        $current = $this->lockedStep($step);

        if ($current->attempts !== $runToken) {
            throw StaleCaptionsRun::forStep((string) $step->getKey(), $runToken, $current->attempts);
        }

        $current->fill(['status' => PipelineStepStatus::Done, 'finished_at' => now()])->save();
    }

    /**
     * The video's `captions` step (created by «Produzir», T09), locked; created here when missing so the result is
     * visible. Steps are never deleted and recreated.
     */
    private function captionsStep(Video $video): PipelineStep
    {
        $step = $video->steps()
            ->where('step', PipelineStepName::Captions)
            ->latest('created_at')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        return $step ?? $video->steps()->create([
            'step' => PipelineStepName::Captions,
            'scene_key' => null,
            'status' => PipelineStepStatus::Pending,
            'attempts' => 0,
        ]);
    }

    /**
     * Marks the step `failed`; with a run token, only while no newer run started.
     */
    private function markFailed(PipelineStep $step, string $message, ?int $runToken = null): void
    {
        DB::transaction(function () use ($step, $message, $runToken): void {
            $current = $this->lockedStep($step);

            if ($runToken !== null && $current->attempts !== $runToken) {
                return;
            }

            $current->fill(['status' => PipelineStepStatus::Failed, 'error' => $message, 'finished_at' => now()])->save();
        });
    }

    private function lockedStep(PipelineStep $step): PipelineStep
    {
        return PipelineStep::query()->whereKey($step->getKey())->lockForUpdate()->firstOrFail();
    }
}
