<?php

declare(strict_types=1);

namespace App\Jobs\Visuals;

use App\Domain\Thumbnails\ThumbnailArtGenerator;
use App\Domain\Thumbnails\ThumbnailProduction;
use App\Domain\Visuals\ImageStepGenerator;
use App\Jobs\Thumbnails\ComposeThumbnail;
use App\Models\PipelineStep;

/**
 * Art of a video's thumbnail (its `thumbnail` step, decision 99), on queue `visual`. The work is done by
 * {@see ThumbnailArtGenerator}; retries, releases and the queued marker are those of {@see GeneratesImageStep}, as
 * for scene images. Once the step is `done` (new or reused art), the three options are composed by
 * {@see ComposeThumbnail} (queue `render`). A job that finds the step already `done` (redelivered) queues the
 * composition when the options are missing or were made from another art.
 */
final class GenerateThumbnailArt extends GeneratesImageStep
{
    public function handle(ThumbnailArtGenerator $generator): void
    {
        $this->run($generator);
    }

    protected function generator(): ImageStepGenerator
    {
        return app(ThumbnailArtGenerator::class);
    }

    protected function afterDone(PipelineStep $step): void
    {
        app(ThumbnailProduction::class)->compose($step);
    }

    /**
     * A redelivered art job on a `done` step (M1): queues the composition when the options are missing or were made
     * from another art (and none is queued).
     */
    protected function foundDone(PipelineStep $step): void
    {
        app(ThumbnailProduction::class)->composeIfNeeded($step);
    }
}
