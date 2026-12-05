<?php

declare(strict_types=1);

namespace App\Jobs\Seo;

use App\Domain\Seo\SeoUnavailable;
use App\Domain\Seo\VideoSeo;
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
 * Writes `videos.seo` ({@see VideoSeo::refresh()}: the script's SEO with chapters from the real audio, never
 * overwriting an owner's edit) and tracks it on the video's `seo` step: `running` → `done`, or `failed` with a
 * pt_BR message. Meant to run after the audio is complete (`VideoAudioCompleted`). Idempotent.
 *
 * Before the audio is complete (a scene without audio, or an `audio` step not `done`) the job is not a failure: the
 * step goes back to `pending` with an «Aguardando o áudio» message and the job ends normally — no retry loop and no
 * `failed_jobs` row. The `VideoAudioCompleted` listener dispatches it again when the audio is done.
 * A revision without scenes fails the step (also without a `failed_jobs` row: there is nothing to retry).
 *
 * Queueing, as the captions job: unique per video while waiting (a second dispatch is dropped while one is queued);
 * the lock is released when processing starts, so a dispatch made during a build (e.g. after «Refazer áudio») runs
 * afterwards. {@see WithoutOverlapping} keeps two builds of a video from running together; the waiting one is
 * released and retried until {@see self::retryUntil()}.
 */
final class BuildSeo implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const int RELEASE_AFTER_SECONDS = 5;

    public const int LOCK_EXPIRES_AFTER_SECONDS = 120;

    public const int RETRY_WINDOW_SECONDS = 600;

    public int $uniqueFor = 600;

    /** Unexpected exceptions allowed before the job fails. */
    public int $maxExceptions = 2;

    /** Below the `default` supervisor's timeout (60 s). */
    public int $timeout = 50;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $videoId)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return $this->videoId;
    }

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
            (new WithoutOverlapping("seo:{$this->videoId}"))
                ->releaseAfter(self::RELEASE_AFTER_SECONDS)
                ->expireAfter(self::LOCK_EXPIRES_AFTER_SECONDS),
        ];
    }

    public function handle(VideoSeo $seo): void
    {
        $video = Video::query()->find($this->videoId);
        if ($video === null) {
            return;
        }

        $step = $this->start($video);

        try {
            $seo->refresh($video);
        } catch (SeoUnavailable $exception) {
            if ($exception->waitsForAudio) {
                $step->forceFill(['status' => PipelineStepStatus::Pending, 'error' => $exception->getMessage(), 'finished_at' => null])->save();
            } else {
                $this->mark($step, PipelineStepStatus::Failed, $exception->getMessage());
            }

            return;
        }

        $this->mark($step, PipelineStepStatus::Done);
    }

    /**
     * Called by the queue when the job fails for good (unexpected exception, timeout, retry window over). Failures
     * already written by {@see self::handle()} are kept.
     */
    public function failed(?Throwable $exception): void
    {
        $step = PipelineStep::query()
            ->where('video_id', $this->videoId)
            ->where('step', PipelineStepName::Seo)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();

        if ($step !== null && $step->status !== PipelineStepStatus::Done) {
            $this->mark($step, PipelineStepStatus::Failed, 'Falha inesperada ao montar o SEO; veja o job com falha no Horizon e tente de novo.');
        }
    }

    /**
     * The video's `seo` step marked `running` (created when missing: steps are never deleted and recreated).
     */
    private function start(Video $video): PipelineStep
    {
        return DB::transaction(function () use ($video): PipelineStep {
            $step = $video->steps()
                ->where('step', PipelineStepName::Seo)
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->first()
                ?? $video->steps()->create([
                    'step' => PipelineStepName::Seo,
                    'scene_key' => null,
                    'status' => PipelineStepStatus::Pending,
                    'attempts' => 0,
                ]);

            $step->forceFill([
                'status' => PipelineStepStatus::Running,
                'attempts' => $step->attempts + 1,
                'started_at' => now(),
                'finished_at' => null,
                'error' => null,
            ])->save();

            return $step;
        });
    }

    private function mark(PipelineStep $step, PipelineStepStatus $status, ?string $error = null): void
    {
        $step->forceFill(['status' => $status, 'error' => $error, 'finished_at' => now()])->save();
    }
}
