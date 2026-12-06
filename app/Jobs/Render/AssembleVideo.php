<?php

declare(strict_types=1);

namespace App\Jobs\Render;

use App\Domain\Render\RenderErrorMessage;
use App\Domain\Render\RenderSteps;
use App\Domain\Render\VideoAssemblyRunner;
use App\Enums\PipelineStepStatus;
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
 * Final assembly of a video (its `render` or `render_compare` step without scene), on queue `render`. The work is done by
 * {@see VideoAssemblyRunner}: each run submits the assembly or reads its status once, then the job releases itself
 * for the next poll. Same deadline and uniqueness as {@see RenderScene}. `outputName` (a ULID chosen at dispatch) names
 * the final file `renders/<video_id>/final/<ulid>.mp4`.
 */
final class AssembleVideo implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const string QUEUE = 'render';

    public int $timeout = 120;

    public int $uniqueFor;

    public string $outputName;

    public function __construct(public string $stepId, ?string $outputName = null)
    {
        $this->onQueue(self::QUEUE);
        $this->uniqueFor = RenderSteps::jobLifetimeSeconds();
        $this->outputName = $outputName ?? Str::lower((string) Str::ulid());
    }

    public function uniqueId(): string
    {
        return $this->stepId;
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addSeconds(RenderSteps::retryUntilSeconds());
    }

    public function handle(VideoAssemblyRunner $runner): void
    {
        $step = PipelineStep::query()->find($this->stepId);
        if ($step === null) {
            return;
        }

        try {
            $delay = $runner->run($step, $this->outputName);
        } catch (Throwable $exception) {
            $this->markFailed($exception);
            $this->fail($exception);

            return;
        }

        if ($delay !== null) {
            $this->release($delay);
        }
    }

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
            ? VideoAssemblyRunner::what($step).': o job terminou sem resposta do renderer.'
            : RenderErrorMessage::unexpected(VideoAssemblyRunner::what($step), $exception));
    }
}
