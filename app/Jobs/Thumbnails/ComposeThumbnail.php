<?php

declare(strict_types=1);

namespace App\Jobs\Thumbnails;

use App\Domain\Render\RenderErrorMessage;
use App\Domain\Thumbnails\ThumbnailCompositor;
use App\Domain\Thumbnails\ThumbnailProduction;
use App\Models\PipelineStep;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use Throwable;

/**
 * Composes the three thumbnail options of a video (its `thumbnail` step, decision 99) on queue `render`
 * (supervisor `supervisor-render`, 1 process, 120 s per run). The work is done by {@see ThumbnailCompositor}: each run
 * takes the snapshots that fit in its time budget and releases itself for the rest, or for the `Retry-After` of a
 * busy renderer (503). Free: nothing is recorded in `cost_ledger`.
 *
 * `$text`: the edited text («Editar texto»), or null to keep the current one. `$runId` names the run's work files,
 * kept between releases. Unique per step (a dispatch while one is queued or running is dropped: the callers check
 * first, {@see ThumbnailProduction::isComposing()}); the queue keeps it until
 * {@see retryUntil()}, whatever the number of releases. An unexpected exception, or the deadline, marks the step
 * `failed` («Tentar de novo» composes again without a new art).
 */
final class ComposeThumbnail implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const string QUEUE = 'render';

    /** How long the job may keep releasing itself (snapshot slots busy, retries). */
    public const int MAX_LIFETIME_SECONDS = 3_600;

    /** Worker timeout of one run (equal to the supervisor's). */
    public int $timeout = 120;

    public int $uniqueFor = self::MAX_LIFETIME_SECONDS + 600;

    public string $runId;

    public function __construct(public string $stepId, public ?string $text = null, ?string $runId = null)
    {
        $this->onQueue(self::QUEUE);
        $this->runId = $runId ?? Str::lower((string) Str::ulid());
    }

    public function uniqueId(): string
    {
        return $this->stepId;
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addSeconds(self::MAX_LIFETIME_SECONDS);
    }

    public function handle(ThumbnailCompositor $compositor): void
    {
        $step = PipelineStep::query()->find($this->stepId);
        if ($step === null) {
            return;
        }

        try {
            $delay = $compositor->run($step, $this->text, $this->runId);
        } catch (Throwable $exception) {
            $compositor->abandon($step, $this->runId, RenderErrorMessage::unexpected('Thumbnail', $exception));
            $this->fail($exception);

            return;
        }

        if ($delay !== null) {
            $this->release($delay);
        }
    }

    /**
     * Called by the queue when the job fails (unexpected exception, timeout, deadline passed).
     */
    public function failed(?Throwable $exception): void
    {
        $step = PipelineStep::query()->find($this->stepId);

        if ($step !== null) {
            app(ThumbnailCompositor::class)->abandon($step, $this->runId, $exception === null
                ? 'Thumbnail: o job terminou sem resposta do renderer. Use «Tentar de novo».'
                : RenderErrorMessage::unexpected('Thumbnail', $exception));
        }
    }
}
