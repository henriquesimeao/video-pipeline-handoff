<?php

declare(strict_types=1);

namespace App\Domain\Thumbnails;

use App\Domain\Visuals\Gemini\GeminiException;
use App\Domain\Visuals\ImageGeneration;
use App\Domain\Visuals\ImageStepGenerator;
use App\Domain\Visuals\ImageTarget;
use App\Domain\Visuals\VisualErrorMessage;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Jobs\Visuals\GenerateThumbnailArt;
use App\Models\PipelineStep;
use App\Models\Video;
use Throwable;

/**
 * Produces the art of a video's `thumbnail` step (decision 99), as run by {@see GenerateThumbnailArt}: the shared
 * scene-image generation ({@see ImageGeneration}: claim, reuse by input hash, budget gate and pause, Gemini call with
 * the real token cost in `cost_ledger`, retries, failures) with the prompt of {@see ThumbnailScript} and the art slot
 * of {@see ThumbnailAssets}. When the step is `done` the job queues the composition of the three options.
 */
final readonly class ThumbnailArtGenerator implements ImageStepGenerator
{
    public function __construct(
        private ImageGeneration $images,
        private ThumbnailAssets $assets,
    ) {}

    public function generate(PipelineStep $step, bool $force = false): ?int
    {
        $step->refresh();

        if ($step->status === PipelineStepStatus::Done || $step->step !== PipelineStepName::Thumbnail) {
            return null;
        }

        return $this->images->generate($step, $force, fn (PipelineStep $step, Video $video): ImageTarget => self::target($video, $this->assets));
    }

    public static function target(Video $video, ThumbnailAssets $assets): ImageTarget
    {
        $script = ThumbnailScript::for($video);

        return new ImageTarget($script->channel, $script->prompt(), $assets);
    }

    public function retrying(PipelineStep $step, GeminiException $exception, int $attempt, int $delaySeconds): void
    {
        $this->images->retrying($step, $exception, $attempt, $delaySeconds);
    }

    public function fail(PipelineStep $step, string $message): void
    {
        $this->images->fail($step, $message);
    }

    public function failureMessage(GeminiException $exception, int $attempts): string
    {
        return VisualErrorMessage::forGemini($exception, $attempts, thumbnail: true);
    }

    public function unexpectedMessage(?Throwable $exception): string
    {
        return $exception === null ? 'Erro inesperado ao gerar a arte da thumbnail.' : VisualErrorMessage::unexpected($exception, thumbnail: true);
    }
}
