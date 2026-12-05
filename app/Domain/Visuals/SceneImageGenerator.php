<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Audio\SceneAudioGenerator;
use App\Domain\Costs\CostEstimator;
use App\Domain\Costs\CostRecorder;
use App\Domain\Costs\VideoBudget;
use App\Domain\Visuals\Gemini\GeminiException;
use App\Domain\Visuals\Gemini\GeminiImageClient;
use App\Domain\Visuals\Gemini\GeminiInvalidResponse;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

/**
 * Produces the image of one scene step (`visual` step with a `scene_key`), as run by {@see GenerateSceneImage}:
 *
 * 1. a `done` step is left alone;
 * 2. **claim** (H1): one conditional UPDATE moves the step to `running` only when it is `pending`, or `running`
 *    with a `started_at` older than {@see staleRunningSeconds()} (a crashed attempt). Only the job whose UPDATE
 *    changed exactly one row goes on, so two jobs of the same step never both pay. A job that finds the step
 *    `running` and not stale gets back how long to wait (the job releases itself until then);
 * 3. the scene's prompt: a video whose Short is not in the revision, or a scene with an empty `prompt`/`query`,
 *    fails the step with a pt_BR reason;
 * 4. reuse (decisions 56 and 84; skipped when forced or after «Refazer imagem», see {@see SceneImageMarkers}): an
 *    image asset of the same channel with the prompt's input hash and its file on disk → this video gets an asset
 *    pointing to the same file, no call, no cost, step `done`;
 * 5. budget gate ({@see VideoBudget::checkStep()}, the step counted once) → not allowed: step `paused`, video
 *    `paused_budget`, the same pt_BR reason as the audio steps (so «Aprovar novo teto» covers both);
 * 6. the Gemini call, then the file first, and `cost_ledger` row (1 image at the price of the prompt's sku) + asset
 *    (with the ledger id in `meta.cost_ledger_id`) + step `done` in one transaction. If recording the cost fails
 *    after the paid call, the file and asset are kept and the step is `failed`; «Tentar de novo» then records the
 *    cost of that generation without calling again;
 * 7. a 2xx answer whose image cannot be used ({@see GeminiInvalidResponse}) is treated as paid: one image is
 *    recorded (no asset), then the job retries once; the second such answer fails the step. A refusal (text only)
 *    records nothing (whether Google bills it is not documented).
 *
 * Gemini failures are thrown to the job, which retries the retryable ones and otherwise calls {@see fail()}.
 *
 * Accepted risk (review L2): if the worker dies after Gemini answered and before the transaction of step 6 commits,
 * the step stays `running`; once stale it is claimed again and a second image is paid. The first one is neither
 * stored nor recorded.
 */
final readonly class SceneImageGenerator
{
    public const string PROVIDER = 'google';

    public const string UNIT_BASE = 'image';

    public const string OPERATION = 'image';

    /** Added to the queue's `retry_after` (and the job timeout) to call a `running` step stale. */
    public const int STALE_MARGIN_SECONDS = 30;

    /** `retry_after` used when the queue connection has none (the Redis value of `config/queue.php`). */
    public const int DEFAULT_RETRY_AFTER_SECONDS = 240;

    /** Unusable paid answers allowed per generation: the first is retried once, the second fails the step. */
    public const int MAX_UNREADABLE_ANSWERS = 2;

    public function __construct(
        private GeminiImageClient $client,
        private CostEstimator $estimator,
        private CostRecorder $recorder,
        private VideoBudget $budget,
        private SceneImageAssets $assets,
    ) {}

    /**
     * Seconds after which a `running` step is a crashed attempt and may be claimed again: above the queue's
     * `retry_after` (a job still reserved by a live worker is never redelivered before it) and above the job
     * timeout (a live call never lasts longer).
     */
    public static function staleRunningSeconds(): int
    {
        $connection = config('queue.default');
        $retryAfter = is_string($connection) ? config("queue.connections.{$connection}.retry_after") : null;
        $retryAfter ??= config('queue.connections.redis.retry_after');
        $retryAfter = is_numeric($retryAfter) ? (int) $retryAfter : self::DEFAULT_RETRY_AFTER_SECONDS;

        return max($retryAfter, GenerateSceneImage::TIMEOUT_SECONDS) + self::STALE_MARGIN_SECONDS;
    }

    /**
     * @param  bool  $force  «Refazer imagem»: never reuse, always generate a new file (also when the redo marker
     *                       of the step is set)
     * @return int|null seconds to wait when another job holds the step (`running`, not stale yet); null when the
     *                  step was handled or needs nothing
     *
     * @throws GeminiException from the call (the job decides about retries)
     */
    public function generate(PipelineStep $step, bool $force = false): ?int
    {
        $step->refresh();

        if ($step->status === PipelineStepStatus::Done || $step->step !== PipelineStepName::Visual || $step->scene_key === null) {
            return null;
        }

        if (! $this->claim($step)) {
            return $this->waitFor($step);
        }

        $step->refresh();
        $stepId = (string) $step->getKey();
        $force = $force || SceneImageMarkers::hasRedo($stepId);
        $video = Video::query()->findOrFail($step->video_id);

        try {
            $script = VisualScript::for($video);
        } catch (VisualScriptException $exception) {
            $this->fail($step, $exception->getMessage());

            return null;
        }

        $prompt = $script->prompt($step->scene_key);
        if ($prompt === null) {
            $this->fail($step, $script->missingPromptReason($step->scene_key));

            return null;
        }

        if (! $force && $this->reuse($video, $step, $script->channel, $prompt)) {
            return null;
        }

        $estimate = $this->estimate($step, $prompt);
        if ($estimate === null) {
            return null;
        }

        $budget = $this->budget->checkStep($step, $estimate);
        if (! $budget->allowed) {
            $this->pause($step, $video, SceneAudioGenerator::budgetReason($budget));

            return null;
        }

        $this->update($step, ['attempts' => $step->attempts + 1, 'estimated_cost_usd' => $estimate]);

        try {
            $image = $this->client->generate($prompt->text, $prompt->aspectRatio, $prompt->size, $prompt->model);
        } catch (GeminiInvalidResponse $exception) {
            $this->recordUnreadable($script->channel, $video, $step, $prompt, $exception);

            if (SceneImageMarkers::addUnreadable($stepId) >= self::MAX_UNREADABLE_ANSWERS) {
                throw $exception->withoutRetry();
            }

            throw $exception;
        }

        $this->store($video, $step, $script->channel, $prompt, $image);

        return null;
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
     * Final failure of the step (the video stays as it is; «Tentar de novo» resets it). The redo intent survives.
     */
    public function fail(PipelineStep $step, string $message): void
    {
        SceneImageMarkers::clearUnreadable((string) $step->getKey());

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
     * Atomically moves the step to `running` (from `pending`, or from a stale `running`).
     */
    private function claim(PipelineStep $step): bool
    {
        $staleBefore = now()->subSeconds(self::staleRunningSeconds());

        $changed = PipelineStep::query()
            ->whereKey($step->getKey())
            ->where(fn (Builder $query): Builder => $query
                ->where('status', PipelineStepStatus::Pending->value)
                ->orWhere(fn (Builder $running): Builder => $running
                    ->where('status', PipelineStepStatus::Running->value)
                    ->where(fn (Builder $old): Builder => $old->whereNull('started_at')->orWhere('started_at', '<', $staleBefore))))
            ->update([
                'status' => PipelineStepStatus::Running->value,
                'error' => null,
                'started_at' => now(),
                'finished_at' => null,
            ]);

        return $changed === 1;
    }

    /**
     * After a lost claim: seconds until the other job's `running` turns stale, or null when the step is in another
     * state (done, failed, paused: nothing to do).
     */
    private function waitFor(PipelineStep $step): ?int
    {
        $step->refresh();
        $startedAt = $step->getAttribute('started_at');

        if ($step->status !== PipelineStepStatus::Running || ! $startedAt instanceof \DateTimeInterface) {
            return null;
        }

        $staleAt = CarbonImmutable::instance($startedAt)->addSeconds(self::staleRunningSeconds());

        return max(1, (int) ceil(now()->diffInSeconds($staleAt, false))) + 1;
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
     * done, recording the cost first when this step generated that image and its own ledger row
     * (`meta.cost_ledger_id`) does not exist — other rows of the step (an unusable answer, an earlier generation)
     * do not count (M3).
     */
    private function completeOwnAsset(Video $video, PipelineStep $step, Channel $channel, ImagePrompt $prompt, Asset $asset): bool
    {
        $generatedHere = $asset->pipeline_step_id === $step->getKey()
            && (SceneImageAssets::meta($asset)['reused_from_asset_id'] ?? null) === null;
        $ledgerId = SceneImageAssets::ledgerId($asset);
        $recorded = $ledgerId !== null && CostLedger::query()->whereKey($ledgerId)->exists();

        try {
            DB::transaction(function () use ($video, $step, $channel, $prompt, $asset, $generatedHere, $recorded): void {
                if ($generatedHere && ! $recorded) {
                    $ledger = $this->recordCost($channel, $video, $step, $prompt);
                    $this->assets->linkLedger($asset, (string) $ledger->getKey());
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

    private function pause(PipelineStep $step, Video $video, string $reason): void
    {
        $this->update($step, ['status' => PipelineStepStatus::Paused, 'error' => $reason, 'finished_at' => null]);

        $video->refresh();
        if ($video->status === VideoStatus::Producing) {
            $video->forceFill(['status' => VideoStatus::PausedBudget])->save();
        }
    }

    /**
     * File first; then ledger row + asset + step `done` in one transaction. A failure to record the cost keeps the
     * file and asset (the call was paid) and fails the step. Either way the redo intent is consumed: a new image
     * is stored.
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
            'cost_ledger_id' => null,
        ];

        try {
            $removed = DB::transaction(function () use ($video, $step, $channel, $prompt, $sceneKey, $inputHash, $path, $checksum, $meta): array {
                $meta['cost_ledger_id'] = (string) $this->recordCost($channel, $video, $step, $prompt)->getKey();
                $removed = $this->assets->attach($video, $step, $sceneKey, $inputHash, $path, $checksum, $meta);
                $this->update($step, ['status' => PipelineStepStatus::Done, 'error' => null, 'finished_at' => now()]);

                return $removed;
            });
            SceneImageMarkers::clearUnreadable((string) $step->getKey());
        } catch (MissingPriceException|InvalidArgumentException $exception) {
            $removed = DB::transaction(function () use ($video, $step, $prompt, $sceneKey, $inputHash, $path, $checksum, $meta, $exception): array {
                $removed = $this->assets->attach($video, $step, $sceneKey, $inputHash, $path, $checksum, $meta);
                $this->fail($step, self::costNotRecorded($prompt, $exception));

                return $removed;
            });
        }

        SceneImageMarkers::clearRedo((string) $step->getKey());
        $this->assets->deleteUnreferencedFiles($removed);
    }

    /**
     * A 2xx answer that could not be used is treated as paid: one image recorded for the step, without an asset.
     * A missing price only logs (the step is retried or failed by the job anyway).
     */
    private function recordUnreadable(Channel $channel, Video $video, PipelineStep $step, ImagePrompt $prompt, GeminiInvalidResponse $exception): void
    {
        try {
            $this->recordCost($channel, $video, $step, $prompt);
        } catch (MissingPriceException|InvalidArgumentException $failure) {
            Log::error('Cost of an unusable Gemini answer not recorded.', [
                'pipeline_step_id' => $step->getKey(),
                'sku' => $prompt->sku(),
                'answer' => $exception->getMessage(),
                'reason' => $failure->getMessage(),
            ]);
        }
    }

    /**
     * @throws MissingPriceException
     * @throws InvalidArgumentException
     */
    private function recordCost(Channel $channel, Video $video, PipelineStep $step, ImagePrompt $prompt): CostLedger
    {
        return $this->recorder->record(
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
