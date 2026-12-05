<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Audio\SceneAudioGenerator;
use App\Domain\Costs\CostEstimator;
use App\Domain\Costs\CostRecorder;
use App\Domain\Costs\VideoBudget;
use App\Domain\Visuals\Gemini\GeminiException;
use App\Domain\Visuals\Gemini\GeminiImageClient;
use App\Domain\Visuals\Gemini\GeneratedImage;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoStatus;
use App\Exceptions\MissingPriceException;
use App\Jobs\Visuals\GenerateSceneImage;
use App\Models\Asset;
use App\Models\Channel;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\Video;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Produces the image of one scene step (`visual` step with a `scene_key`), as run by {@see GenerateSceneImage}:
 *
 * 1. a `done` step is left alone;
 * 2. reuse (decision 56; skipped when forced): an image asset with the prompt's input hash and its file on disk →
 *    this video gets an asset pointing to the same file, no call, no cost, step `done`;
 * 3. budget gate ({@see VideoBudget::checkStep()}, the step counted once) → not allowed: step `paused`, video
 *    `paused_budget`, the same pt_BR reason as the audio steps (so «Aprovar novo teto» covers both);
 * 4. step `running`, the Gemini call, then the file first, and asset + `cost_ledger` row (1 image at the price of the
 *    prompt's sku) + step `done` in one transaction. If recording the cost fails after the paid call, the file and
 *    asset are kept and the step is `failed`; «Tentar de novo» then records the cost without calling again.
 *
 * Gemini failures are thrown to the job, which retries the retryable ones and otherwise calls {@see fail()}.
 */
final readonly class SceneImageGenerator
{
    public const string PROVIDER = 'google';

    public const string UNIT_BASE = 'image';

    public const string OPERATION = 'image';

    /**
     * A `running` step older than this is a crashed attempt (the job timeout is 180 s), not a call in flight: its
     * own retry may run it again.
     */
    public const int STALE_RUNNING_SECONDS = 200;

    public function __construct(
        private GeminiImageClient $client,
        private CostEstimator $estimator,
        private CostRecorder $recorder,
        private VideoBudget $budget,
        private SceneImageAssets $assets,
    ) {}

    /**
     * @param  bool  $force  «Refazer imagem»: never reuse, always generate a new file
     *
     * @throws GeminiException from the call (the job decides about retries)
     */
    public function generate(PipelineStep $step, bool $force = false): void
    {
        $step->refresh();

        if ($step->status === PipelineStepStatus::Done || $step->step !== PipelineStepName::Visual || $step->scene_key === null) {
            return;
        }

        $video = Video::query()->findOrFail($step->video_id);
        $script = VisualScript::for($video);
        $prompt = $script->prompt($step->scene_key);

        if ($prompt === null) {
            $this->fail($step, sprintf('A cena %s não existe na revisão deste vídeo ou não precisa de imagem.', $step->scene_key));

            return;
        }

        if (! $force && $this->reuse($video, $step, $script->channel, $prompt)) {
            return;
        }

        $estimate = $this->estimate($step, $prompt);
        if ($estimate === null) {
            return;
        }

        $budget = $this->budget->checkStep($step, $estimate);
        if (! $budget->allowed) {
            $this->pause($step, $video, SceneAudioGenerator::budgetReason($budget));

            return;
        }

        if (! $this->start($step, $estimate)) {
            return;
        }

        $image = $this->client->generate($prompt->text, $prompt->aspectRatio, $prompt->size);

        $this->store($video, $step, $script->channel, $prompt, $image);
    }

    /**
     * A retryable failure: the step waits for the job's next attempt (`pending`, counted in the budget).
     */
    public function retrying(PipelineStep $step, GeminiException $exception, int $attempt, int $delaySeconds): void
    {
        $this->update($step, [
            'status' => PipelineStepStatus::Pending,
            'error' => VisualErrorMessage::retrying($exception, $attempt, $delaySeconds),
            'finished_at' => null,
        ]);
    }

    /**
     * Final failure of the step (the video stays as it is; «Tentar de novo» resets it).
     */
    public function fail(PipelineStep $step, string $message): void
    {
        $this->update($step, [
            'status' => PipelineStepStatus::Failed,
            'error' => $message,
            'finished_at' => now(),
        ]);
    }

    /**
     * Estimate in USD of one image at the prompt's sku (decision 72).
     *
     * @throws MissingPriceException
     * @throws InvalidArgumentException when the price is not per image
     */
    public function estimateFor(ImagePrompt $prompt): string
    {
        return $this->estimator->estimate(self::PROVIDER, $prompt->sku(), 1, expectedBase: self::UNIT_BASE);
    }

    public static function missingPrice(string $sku): string
    {
        return sprintf('Sem preço vigente %s/%s: cadastre-o em Preços e use «Tentar de novo».', self::PROVIDER, $sku);
    }

    public static function priceNotPerImage(string $sku): string
    {
        return sprintf('O preço vigente %s/%s não é por imagem: cadastre um preço com unidade «image».', self::PROVIDER, $sku);
    }

    /**
     * @return bool whether the step was handled without calling the API (done, or failed because its cost could
     *              not be recorded)
     */
    private function reuse(Video $video, PipelineStep $step, Channel $channel, ImagePrompt $prompt): bool
    {
        $sceneKey = (string) $step->scene_key;
        $asset = $this->assets->findReusable($prompt->inputHash(), $video, $sceneKey);

        if ($asset === null) {
            return false;
        }

        if ($asset->video_id === $video->getKey()) {
            return $this->completeOwnAsset($video, $step, $channel, $prompt, $asset);
        }

        $removed = DB::transaction(function () use ($video, $step, $sceneKey, $asset): array {
            $removed = $this->assets->attachReused($video, $step, $sceneKey, $asset);
            $this->update($step, [
                'status' => PipelineStepStatus::Done,
                'estimated_cost_usd' => '0',
                'error' => null,
                'finished_at' => now(),
            ]);

            return $removed;
        });

        $this->assets->deleteUnreferencedFiles($removed);

        return true;
    }

    /**
     * The video already has this scene's image (e.g. the cost could not be recorded after the call): the step is
     * done, recording the cost first when this step generated it and no ledger row exists yet.
     */
    private function completeOwnAsset(Video $video, PipelineStep $step, Channel $channel, ImagePrompt $prompt, Asset $asset): bool
    {
        $generatedHere = $asset->pipeline_step_id === $step->getKey()
            && (SceneImageAssets::meta($asset)['reused_from_asset_id'] ?? null) === null;

        try {
            DB::transaction(function () use ($video, $step, $channel, $prompt, $generatedHere): void {
                if ($generatedHere && CostLedger::query()->where('pipeline_step_id', $step->getKey())->doesntExist()) {
                    $this->recordCost($channel, $video, $step, $prompt);
                }

                $this->update($step, ['status' => PipelineStepStatus::Done, 'error' => null, 'finished_at' => now()]);
            });
        } catch (MissingPriceException|InvalidArgumentException $exception) {
            // Still handled: never pay for the same image twice.
            $this->fail($step, self::costNotRecorded($prompt, $exception));
        }

        return true;
    }

    private function estimate(PipelineStep $step, ImagePrompt $prompt): ?string
    {
        try {
            return $this->estimateFor($prompt);
        } catch (MissingPriceException) {
            $this->fail($step, self::missingPrice($prompt->sku()));
        } catch (InvalidArgumentException) {
            $this->fail($step, self::priceNotPerImage($prompt->sku()));
        }

        return null;
    }

    /**
     * @return bool whether the step is now `running` and the call may be made (false for a duplicate job of a step
     *              whose call is in flight)
     */
    private function start(PipelineStep $step, string $estimate): bool
    {
        $step->refresh();
        $startedAt = $step->getAttribute('started_at');

        if ($step->status === PipelineStepStatus::Done) {
            return false;
        }

        if ($step->status === PipelineStepStatus::Running
            && $startedAt instanceof \DateTimeInterface
            && CarbonImmutable::instance($startedAt)->gte(now()->subSeconds(self::STALE_RUNNING_SECONDS))) {
            return false;
        }

        $this->update($step, [
            'status' => PipelineStepStatus::Running,
            'attempts' => $step->attempts + 1,
            'estimated_cost_usd' => $estimate,
            'error' => null,
            'started_at' => now(),
            'finished_at' => null,
        ]);

        return true;
    }

    private function pause(PipelineStep $step, Video $video, string $reason): void
    {
        $this->update($step, ['status' => PipelineStepStatus::Paused, 'error' => $reason, 'finished_at' => null]);

        $video->refresh();
        if ($video->status === VideoStatus::Producing) {
            $video->forceFill(['status' => VideoStatus::PausedBudget])->save();
        }
    }

    /**
     * File first; then asset + ledger row + step `done` in one transaction. A failure to record the cost keeps the
     * file and asset (the call was paid) and fails the step.
     *
     * @throws RuntimeException when the file cannot be written
     */
    private function store(Video $video, PipelineStep $step, Channel $channel, ImagePrompt $prompt, GeneratedImage $image): void
    {
        $path = $this->assets->write($prompt, $image);
        $checksum = hash('sha256', $image->bytes);
        $sceneKey = $prompt->sceneId;
        $inputHash = $prompt->inputHash();
        $meta = [
            'prompt' => $prompt->text,
            'model' => $prompt->model,
            'aspect_ratio' => $prompt->aspectRatio,
            'image_size' => $prompt->size,
            'width' => $image->width,
            'height' => $image->height,
            'mime_type' => $image->mimeType,
            'source_type' => $prompt->sourceType,
            'reused_from_asset_id' => null,
        ];

        try {
            $removed = DB::transaction(function () use ($video, $step, $channel, $prompt, $sceneKey, $inputHash, $path, $checksum, $meta): array {
                $removed = $this->assets->attach($video, $step, $sceneKey, $inputHash, $path, $checksum, $meta);
                $this->recordCost($channel, $video, $step, $prompt);
                $this->update($step, ['status' => PipelineStepStatus::Done, 'error' => null, 'finished_at' => now()]);

                return $removed;
            });
        } catch (MissingPriceException|InvalidArgumentException $exception) {
            $removed = DB::transaction(function () use ($video, $step, $prompt, $sceneKey, $inputHash, $path, $checksum, $meta, $exception): array {
                $removed = $this->assets->attach($video, $step, $sceneKey, $inputHash, $path, $checksum, $meta);
                $this->fail($step, self::costNotRecorded($prompt, $exception));

                return $removed;
            });
        }

        $this->assets->deleteUnreferencedFiles($removed);
    }

    /**
     * @throws MissingPriceException
     * @throws InvalidArgumentException
     */
    private function recordCost(Channel $channel, Video $video, PipelineStep $step, ImagePrompt $prompt): void
    {
        $this->recorder->record(
            self::PROVIDER, $prompt->sku(), self::OPERATION, 1, $channel, $video, $step,
            expectedBase: self::UNIT_BASE,
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function update(PipelineStep $step, array $attributes): void
    {
        $step->forceFill($attributes)->save();
    }

    private static function costNotRecorded(ImagePrompt $prompt, MissingPriceException|InvalidArgumentException $exception): string
    {
        $reason = $exception instanceof MissingPriceException ? self::missingPrice($prompt->sku()) : self::priceNotPerImage($prompt->sku());

        return 'A imagem foi gerada e guardada, mas o custo não foi registrado. '.$reason
            .' Ao tentar de novo, o custo é registrado sem gerar a imagem outra vez.';
    }
}
