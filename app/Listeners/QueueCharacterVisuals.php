<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Domain\Visuals\VisualProduction;
use App\Events\VideoAudioCompleted;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Every scene of the video has its audio: queue the `visual` steps of its character scenes (decision 104), which wait
 * for the real scene lengths to choose a bank clip. Run after the current database transaction commits. A queue
 * failure is reported and never breaks the audio completion: the steps stay `pending` and «Retomar» queues them.
 * Registered by Laravel's event discovery (`app/Listeners`).
 */
final class QueueCharacterVisuals
{
    public function handle(VideoAudioCompleted $event): void
    {
        $video = $event->video;

        DB::afterCommit(static function () use ($video): void {
            try {
                app(VisualProduction::class)->dispatchCharacterScenes($video);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
