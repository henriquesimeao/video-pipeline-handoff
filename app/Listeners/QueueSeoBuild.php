<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\VideoAudioCompleted;
use App\Jobs\Seo\BuildSeo;

/**
 * Every scene of the video has its audio and the narration was (re)built: queue the SEO with chapters from the real
 * audio (decision 69), next to the captions ({@see QueueCaptionsBuild}). Dispatched after the current database
 * transaction commits, so the job sees the new assets. Registered by Laravel's event discovery (`app/Listeners`).
 */
final class QueueSeoBuild
{
    public function handle(VideoAudioCompleted $event): void
    {
        BuildSeo::dispatch((string) $event->video->getKey())->afterCommit();
    }
}
