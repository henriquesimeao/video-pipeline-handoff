<?php

declare(strict_types=1);

namespace App\Jobs\Captions;

use App\Domain\Captions\CaptionsFailed;
use App\Domain\Captions\VideoCaptions;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/**
 * Builds the SRT, VTT and `words.json` captions of a video ({@see VideoCaptions}) and tracks them on the video's
 * `captions` step: `running` → `done`, or `failed` with a pt_BR message.
 *
 * Unique per video: a second dispatch is dropped while one is waiting in the queue (it would read the same files).
 * The lock is released when processing starts, so a dispatch made while it runs (e.g. after «Refazer áudio») is
 * queued and runs afterwards; {@see WithoutOverlapping} keeps two of them from running at the same time.
 *
 * A missing or invalid alignment file fails the step and the job at once (no retry: the audio must be redone).
 */
final class BuildCaptions implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /**
     * Attempts, including releases by {@see WithoutOverlapping}.
     */
    public int $tries = 5;

    /**
     * Unexpected exceptions allowed before the job fails.
     */
    public int $maxExceptions = 2;

    public int $timeout = 120;

    public function __construct(public readonly string $videoId)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return $this->videoId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("captions:{$this->videoId}"))->releaseAfter(15)->expireAfter(300)];
    }

    public function handle(VideoCaptions $captions): void
    {
        $video = Video::query()->findOrFail($this->videoId);
        $step = $this->captionsStep($video);

        $step->fill([
            'status' => PipelineStepStatus::Running,
            'attempts' => $step->attempts + 1,
            'started_at' => now(),
            'finished_at' => null,
            'error' => null,
        ])->save();

        try {
            $captions->build($video, $step);
        } catch (CaptionsFailed $exception) {
            $this->markFailed($step, $exception->getMessage());
            $this->fail($exception);

            return;
        }

        $step->fill(['status' => PipelineStepStatus::Done, 'finished_at' => now()])->save();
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
     * The video's `captions` step (created by «Produzir», T09); created here when missing so the result is visible.
     * Steps are never deleted and recreated.
     */
    private function captionsStep(Video $video): PipelineStep
    {
        $step = $video->steps()
            ->where('step', PipelineStepName::Captions)
            ->latest('created_at')
            ->orderByDesc('id')
            ->first();

        return $step ?? $video->steps()->create([
            'step' => PipelineStepName::Captions,
            'scene_key' => null,
            'status' => PipelineStepStatus::Pending,
            'attempts' => 0,
        ]);
    }

    private function markFailed(PipelineStep $step, string $message): void
    {
        $step->fill(['status' => PipelineStepStatus::Failed, 'error' => $message, 'finished_at' => now()])->save();
    }
}
