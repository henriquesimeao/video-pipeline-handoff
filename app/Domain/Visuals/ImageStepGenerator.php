<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Visuals\Gemini\GeminiException;
use App\Jobs\Visuals\GeneratesImageStep;
use App\Models\PipelineStep;
use Throwable;

/**
 * A service that produces the Gemini image of a step, as run by a {@see GeneratesImageStep} job: the scene images
 * ({@see SceneImageGenerator}) and the thumbnail art (T15). Both delegate the work to {@see ImageGeneration}.
 */
interface ImageStepGenerator
{
    /**
     * @param  bool  $force  generate a new image, never reuse
     * @return int|null seconds to wait when another job holds the step; null when it was handled or needs nothing
     *
     * @throws GeminiException from the call (the job decides about retries)
     */
    public function generate(PipelineStep $step, bool $force = false): ?int;

    /**
     * A retryable failure: the step waits for the job's next attempt.
     */
    public function retrying(PipelineStep $step, GeminiException $exception, int $attempt, int $delaySeconds): void;

    /**
     * Final failure of the step.
     */
    public function fail(PipelineStep $step, string $message): void;

    /**
     * pt_BR message of a final Gemini failure after `$attempts` attempts.
     */
    public function failureMessage(GeminiException $exception, int $attempts): string;

    /**
     * pt_BR message of an unexpected error (null: the job ended without an exception, e.g. a timeout).
     */
    public function unexpectedMessage(?Throwable $exception): string;
}
