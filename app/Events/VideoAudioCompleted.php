<?php

declare(strict_types=1);

namespace App\Events;

use App\Jobs\Captions\BuildCaptions;
use App\Listeners\QueueCaptionsBuild;
use App\Listeners\QueueCharacterVisuals;
use App\Models\Video;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Every scene of the video has its audio and the full narration was (re)built: `videos.duration_ms` is set and
 * `videos/<video_id>/narration.wav` exists. Dispatched again after a scene is redone. The captions (T10) listen to it
 * ({@see QueueCaptionsBuild} → {@see BuildCaptions}), and so do the character scenes (decision 104,
 * {@see QueueCharacterVisuals}).
 */
final class VideoAudioCompleted
{
    use Dispatchable, SerializesModels;

    public function __construct(public Video $video) {}
}
