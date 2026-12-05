<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\VideoAudioCompleted;
use App\Jobs\Captions\BuildCaptions;

/**
 * Every scene of the video has its audio and the narration was (re)built: queue the captions (T10, decision 54).
 * Dispatched after the current database transaction commits, so the job sees the new alignment assets.
 * Registered by Laravel's event discovery (`app/Listeners`).
 */
final class QueueCaptionsBuild
{
    public function handle(VideoAudioCompleted $event): void
    {
        BuildCaptions::dispatch((string) $event->video->getKey())->afterCommit();
    }
}
