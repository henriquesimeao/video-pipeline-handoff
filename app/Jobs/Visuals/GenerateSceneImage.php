<?php

declare(strict_types=1);

namespace App\Jobs\Visuals;

use App\Domain\Visuals\ImageStepGenerator;
use App\Domain\Visuals\SceneImageGenerator;

/**
 * Image of one scene (one `visual` pipeline step), on queue `visual`. The work is done by {@see SceneImageGenerator};
 * retries, releases and the queued marker are those of {@see GeneratesImageStep}.
 */
final class GenerateSceneImage extends GeneratesImageStep
{
    public function handle(SceneImageGenerator $generator): void
    {
        $this->run($generator);
    }

    protected function generator(): ImageStepGenerator
    {
        return app(SceneImageGenerator::class);
    }
}
