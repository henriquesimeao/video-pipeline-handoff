<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Jobs\Render\AssembleVideo;
use App\Jobs\Render\RenderScene;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Bus\UniqueLock;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Cache;

/**
 * Whether a video's render is under way (T14f H1): a `render` or `render_compare` step `pending` or `running` whose job
 * is queued (holds its unique lock). A step whose job is gone is stuck, not in progress («Renderizar» or «Retomar»
 * recover it).
 *
 * While a render is under way, «Refazer áudio», «Refazer imagem», «Refazer trilha» and their «Tentar de novo» are
 * refused ({@see assertIdle()}): the scenes rendered so far would not match the new inputs. No dependencies, so the
 * audio, image and music services can use it.
 */
final readonly class RenderActivity
{
    public function isInProgress(Video|string $video): bool
    {
        $steps = PipelineStep::query()
            ->where('video_id', $video instanceof Video ? $video->getKey() : $video)
            ->whereIn('step', array_map(static fn (PipelineStepName $name): string => $name->value, RenderSteps::NAMES))
            ->whereIn('status', [PipelineStepStatus::Pending->value, PipelineStepStatus::Running->value])
            ->get(['id', 'video_id', 'step', 'scene_key', 'status']);

        foreach ($steps as $step) {
            if ($this->isQueued($step)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws RenderInProgress
     */
    public function assertIdle(Video|string $video): void
    {
        if ($this->isInProgress($video)) {
            throw RenderInProgress::make();
        }
    }

    /**
     * Whether a job of the render step holds its unique lock (queued, waiting the next poll or running). Read without
     * taking the lock, so a concurrent dispatch is never dropped because of this check.
     */
    public function isQueued(PipelineStep $step): bool
    {
        $lock = Cache::lock(UniqueLock::getKey(self::job($step)), 1);

        if ($lock instanceof Lock) {
            return $lock->isLocked();
        }

        if (! $lock->get()) {
            return true;
        }

        $lock->release();

        return false;
    }

    public static function job(PipelineStep $step): ShouldBeUnique
    {
        return $step->scene_key === null ? new AssembleVideo((string) $step->getKey()) : new RenderScene((string) $step->getKey());
    }
}
