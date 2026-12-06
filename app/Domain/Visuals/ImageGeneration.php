<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Audio\SceneAudioGenerator;
use App\Domain\Costs\VideoBudget;
use App\Domain\Visuals\Gemini\GeminiBlocked;
use App\Domain\Visuals\Gemini\GeminiException;
use App\Domain\Visuals\Gemini\GeminiImageClient;
use App\Domain\Visuals\Gemini\GeminiInvalidResponse;
use App\Domain\Visuals\Gemini\GeminiUsage;
use App\Domain\Visuals\Gemini\GeneratedImage;
use App\Domain\Visuals\Gemini\InputImage;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoStatus;
use App\Exceptions\MissingPriceException;
use App\Jobs\Visuals\GeneratesImageStep;
use App\Models\Asset;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\Video;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Produces the Gemini image of one step (a scene `visual` step, or the art of the `thumbnail` step, T15), as run by a
 * {@see GeneratesImageStep} job. Shared by {@see SceneImageGenerator} and the thumbnail art; what differs (the
 * prompt and where the asset goes) comes from an {@see ImageTarget}:
 *
 * 1. **claim** (H1): one conditional UPDATE moves the step to `running` only when it is `pending`, or `running`
 *    with a `started_at` older than {@see staleRunningSeconds()} (a crashed attempt). Only the job whose UPDATE
 *    changed exactly one row goes on, so two jobs of the same step never both pay. A job that finds the step
 *    `running` and not stale gets back how long to wait (the job releases itself until then);
 * 2. the target (prompt, channel, slot); a pt_BR reason instead fails the step;
 * 3. reuse (decisions 56 and 84; skipped when forced or after a redo, see {@see SceneImageMarkers}): an asset of the
 *    slot with the prompt's input hash and its file on disk → this video gets an asset pointing to the same file, no
 *    call, no cost, step `done`;
 * 4. budget gate ({@see VideoBudget::checkStep()}, the step counted once) → not allowed: step `paused`, video
 *    `paused_budget`, the same pt_BR reason as the audio steps (so «Aprovar novo teto» covers every step);
 * 5. the Gemini call, then the file first, and the `cost_ledger` rows (by tokens, decision 88: up to three rows,
 *    see {@see ImageCost}; the response's `usage`, or the estimate of one image when it has none) + asset (with the
 *    ledger ids in `meta.cost_ledger_ids` and the tokens in `meta.usage`) + step `done` in one transaction. If
 *    recording the cost fails after the paid call, the file and asset are kept and the step is `failed`; «Tentar
 *    de novo» then records the cost of that generation (from the asset's `meta.usage`) without calling again;
 * 6. a 2xx answer whose image cannot be used ({@see GeminiInvalidResponse}) is treated as paid: its `usage` (or
 *    the estimate of one image) is recorded (no asset), then the job retries once; the second such answer fails
 *    the step. A refusal (text only) is recorded only when its `usage` reports output or thinking tokens (it was
 *    billed); without `usage` nothing is recorded.
 *
 * A cost recorded from an estimate (no `usage` in the response) is marked `estimated` in the asset's `meta.usage`
 * (`cost_ledger` has no column for it); for unusable answers, which have no asset, it is logged.
 *
 * Gemini failures are thrown to the job, which retries the retryable ones and otherwise fails the step.
 *
 * Accepted risk (review L2): if the worker dies after Gemini answered and before the transaction of step 5 commits,
 * the step stays `running`; once stale it is claimed again and a second image is paid. The first one is neither
 * stored nor recorded.
 */
final readonly class ImageGeneration
{
    /** Added to the queue's `retry_after` (and the job timeout) to call a `running` step stale. */
    public const int STALE_MARGIN_SECONDS = 30;

    /** `retry_after` used when the queue connection has none (the Redis value of `config/queue.php`). */
    public const int DEFAULT_RETRY_AFTER_SECONDS = 240;

    /** Unusable paid answers allowed per generation: the first is retried once, the second fails the step. */
    public const int MAX_UNREADABLE_ANSWERS = 2;

    public function __construct(
        private GeminiImageClient $client,
        private ImageCost $cost,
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

        return max($retryAfter, GeneratesImageStep::TIMEOUT_SECONDS) + self::STALE_MARGIN_SECONDS;
    }

    /**
     * Runs steps 1–6 for a step the caller already checked (right type, not `done`).
     *
     * @param  bool  $force  never reuse, always generate a new file (also when the redo marker of the step is set)
     * @param  Closure(PipelineStep, Video): (ImageTarget|string)  $target  the prompt and slot of the claimed step, or
     *                                                                      the pt_BR reason it cannot have an image
     * @return int|null seconds to wait when another job holds the step (`running`, not stale yet); null when the
     *                  step was handled or needs nothing
     *
     * @throws GeminiException from the call (the job decides about retries)
     */
    public function generate(PipelineStep $step, bool $force, Closure $target): ?int
    {
        if (! $this->claim($step)) {
            return $this->waitFor($step);
        }

        $step->refresh();
        $stepId = (string) $step->getKey();
        $force = $force || SceneImageMarkers::hasRedo($stepId);
        $video = Video::query()->findOrFail($step->video_id);

        $resolved = $target($step, $video);
        if (is_string($resolved)) {
            $this->fail($step, $resolved);

            return null;
        }

        $prompt = $resolved->prompt;

        if (! $force && $this->reuse($video, $step, $resolved)) {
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

        $inputImages = $this->inputImages($prompt);
        if (is_string($inputImages)) {
            $this->fail($step, $inputImages);

            return null;
        }

        $this->update($step, ['attempts' => $step->attempts + 1, 'estimated_cost_usd' => $estimate]);

        try {
            $image = $this->client->generate($prompt->text, $prompt->aspectRatio, $prompt->size, $prompt->model, inputImages: $inputImages);
        } catch (GeminiInvalidResponse $exception) {
            $this->recordAnswerWithoutImage($resolved, $video, $step, $exception, $exception->usage ?? GeminiUsage::estimate($prompt->size, count($prompt->references)));

            if (SceneImageMarkers::addUnreadable($stepId) >= self::MAX_UNREADABLE_ANSWERS) {
                throw $exception->withoutRetry();
            }

            throw $exception;
        } catch (GeminiBlocked $exception) {
            if ($exception->usage !== null && $exception->usage->hasOutputTokens()) {
                $this->recordAnswerWithoutImage($resolved, $video, $step, $exception, $exception->usage);
            }

            throw $exception;
        }

        $this->store($video, $step, $resolved, $image);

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
     * Estimate in USD of one image of the prompt, by tokens (decision 88; see {@see ImageCost::estimate()}).
     *
     * @throws MissingPriceException
     * @throws InvalidArgumentException when a price is not per tokens
     */
    public function estimateFor(ImagePrompt $prompt): string
    {
        return $this->cost->estimate($prompt);
    }

    public static function missingPrice(string $sku): string
    {
        return sprintf('Sem preço vigente %s/%s: cadastre-o em Preços e use «Tentar de novo».', ImageCost::PROVIDER, $sku);
    }

    /**
     * The token prices of the model are not usable (not per tokens, or the amount is out of range).
     */
    public static function priceNotPerToken(string $model): string
    {
        return sprintf(
            'Os preços vigentes %s/%s (-input, -output-text e -output-image) devem ser por tokens: cadastre-os com unidade «1M tokens».',
            ImageCost::PROVIDER,
            strtolower($model),
        );
    }

    /**
     * pt_BR reason for a price failure: the missing sku, or the token prices of the model.
     */
    public static function priceProblem(ImagePrompt $prompt, MissingPriceException|InvalidArgumentException $exception): string
    {
        return $exception instanceof MissingPriceException ? self::missingPrice($exception->sku) : self::priceNotPerToken($prompt->model);
    }

    /**
     * Atomically moves the step to `running` (from `pending`, or from a stale `running`), as step 1 does. Also used by
     * the character scenes that resolve to a bank clip (no Gemini call, T18a).
     */
    public function claimStep(PipelineStep $step): bool
    {
        return $this->claim($step);
    }

    /**
     * After a lost {@see claimStep()}: seconds until the other job's `running` turns stale, or null.
     */
    public function waitForStep(PipelineStep $step): ?int
    {
        return $this->waitFor($step);
    }

    /**
     * The prompt's reference images (decision 104) read from their disk, in order; a pt_BR reason when one is missing
     * or its bytes no longer match the sha256 the input hash was built with (the image was replaced on disk).
     *
     * @return list<InputImage>|string
     */
    private function inputImages(ImagePrompt $prompt): array|string
    {
        $raw = [];

        foreach ($prompt->references as $reference) {
            try {
                $bytes = Storage::disk($reference->disk)->get($reference->path);
            } catch (Throwable) {
                $bytes = null;
            }

            if (! is_string($bytes) || $bytes === '' || hash('sha256', $bytes) !== $reference->sha256) {
                return sprintf(
                    'A imagem de referência «%s» do personagem não está no disco ou mudou: confira as imagens aprovadas do personagem e use «Tentar de novo».',
                    $reference->role,
                );
            }

            $raw[] = $bytes;
        }

        // The request carries all the references inline (Gemini takes ~20 MB): over the total budget, every one is
        // downscaled, not only the big ones (the hash has the original sha256s and these settings).
        $always = array_sum(array_map('strlen', $raw)) > ReferenceImageFitter::maxTotalBytes();

        $images = [];
        $total = 0;

        foreach ($prompt->references as $index => $reference) {
            // Too big to send inline: a downscaled JPEG.
            $fitted = ReferenceImageFitter::fit($raw[$index], $reference->mime, $always);

            if ($fitted === null) {
                return sprintf(
                    'A imagem de referência «%s» do personagem é grande demais e não pôde ser reduzida: aprove uma imagem menor e use «Tentar de novo».',
                    $reference->role,
                );
            }

            $total += strlen($fitted['bytes']);
            $images[] = new InputImage($fitted['mime'], $fitted['bytes']);
        }

        if ($total > ReferenceImageFitter::maxTotalBytes()) {
            return sprintf(
                'As imagens de referência (%s) somam %s MB mesmo reduzidas, acima do limite de %s MB por pedido: aprove imagens menores e use «Tentar de novo».',
                implode(', ', array_map(static fn (ImageReference $reference): string => '«'.$reference->role.'»', $prompt->references)),
                number_format($total / 1_048_576, 1, ',', '.'),
                number_format(ReferenceImageFitter::maxTotalBytes() / 1_048_576, 1, ',', '.'),
            );
        }

        return $images;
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
    private function reuse(Video $video, PipelineStep $step, ImageTarget $target): bool
    {
        $asset = $target->slot->findReusable($target->prompt->inputHash(), $video);

        if ($asset === null) {
            return false;
        }

        if ($asset->video_id === $video->getKey()) {
            return $this->completeOwnAsset($video, $step, $target, $asset);
        }

        $removed = DB::transaction(function () use ($video, $step, $target, $asset): array {
            $removed = $target->slot->attachReused($video, $step, $asset);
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
     * The video already has this image (e.g. the cost could not be recorded after the call): the step is done,
     * recording the cost first when this step generated that image and none of its own ledger rows
     * (`meta.cost_ledger_ids`, or the older `meta.cost_ledger_id`) exists — other rows of the step (an unusable
     * answer, an earlier generation) do not count (M3). The tokens come from the asset's `meta.usage` (the estimate
     * of one image when it has none).
     */
    private function completeOwnAsset(Video $video, PipelineStep $step, ImageTarget $target, Asset $asset): bool
    {
        $prompt = $target->prompt;
        $meta = SceneImageAssets::meta($asset);
        $generatedHere = $asset->pipeline_step_id === $step->getKey()
            && ($meta['reused_from_asset_id'] ?? null) === null;
        $ledgerIds = SceneImageAssets::ledgerIds($asset);
        $recorded = $ledgerIds !== [] && CostLedger::query()->whereKey($ledgerIds)->exists();
        $usage = GeminiUsage::fromArray($meta['usage'] ?? null) ?? GeminiUsage::estimate($prompt->size, count($prompt->references));
        $model = is_string($meta['model'] ?? null) && $meta['model'] !== '' ? $meta['model'] : $prompt->model;

        try {
            DB::transaction(function () use ($video, $step, $target, $asset, $generatedHere, $recorded, $usage, $model): void {
                if ($generatedHere && ! $recorded) {
                    $rows = $this->cost->record($model, $usage, $target->channel, $video, $step);
                    $this->assets->linkLedger($asset, self::ids($rows));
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
        } catch (MissingPriceException|InvalidArgumentException $exception) {
            $this->fail($step, self::priceProblem($prompt, $exception));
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
    private function store(Video $video, PipelineStep $step, ImageTarget $target, GeneratedImage $image): void
    {
        $prompt = $target->prompt;
        $slot = $target->slot;
        $path = $slot->write($video, $prompt, $image);
        $checksum = hash('sha256', $image->bytes);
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
            'cost_ledger_ids' => [],
            'usage' => $image->usage->toArray(),
            ...$slot->meta(),
        ];

        try {
            $removed = DB::transaction(function () use ($video, $step, $target, $image, $inputHash, $path, $checksum, $meta): array {
                $meta['cost_ledger_ids'] = self::ids($this->cost->record($target->prompt->model, $image->usage, $target->channel, $video, $step));
                $removed = $target->slot->attach($video, $step, $inputHash, $path, $checksum, $meta);
                $this->update($step, ['status' => PipelineStepStatus::Done, 'error' => null, 'finished_at' => now()]);

                return $removed;
            });
            SceneImageMarkers::clearUnreadable((string) $step->getKey());
        } catch (MissingPriceException|InvalidArgumentException $exception) {
            $removed = DB::transaction(function () use ($video, $step, $target, $inputHash, $path, $checksum, $meta, $exception): array {
                $removed = $target->slot->attach($video, $step, $inputHash, $path, $checksum, $meta);
                $this->fail($step, self::costNotRecorded($target->prompt, $exception));

                return $removed;
            });
        }

        SceneImageMarkers::clearRedo((string) $step->getKey());
        $this->assets->deleteUnreferencedFiles($removed);
    }

    /**
     * A 2xx answer without a usable image that was billed (an unusable answer, or a refusal reporting output
     * tokens): its tokens are recorded for the step, without an asset, all rows in one transaction. A missing
     * price only logs (the step is retried or failed by the job anyway); an estimated usage is logged too, since
     * no asset carries the mark.
     */
    private function recordAnswerWithoutImage(ImageTarget $target, Video $video, PipelineStep $step, GeminiException $exception, GeminiUsage $usage): void
    {
        $prompt = $target->prompt;

        try {
            DB::transaction(fn (): array => $this->cost->record($prompt->model, $usage, $target->channel, $video, $step));

            if ($usage->estimated) {
                Log::info('Cost of a Gemini answer without image recorded from an estimate (no usage in the response).', [
                    'pipeline_step_id' => $step->getKey(),
                    'usage' => $usage->toArray(),
                ]);
            }
        } catch (MissingPriceException|InvalidArgumentException $failure) {
            Log::error('Cost of an unusable Gemini answer not recorded.', [
                'pipeline_step_id' => $step->getKey(),
                'skus' => array_values($prompt->skus()),
                'answer' => $exception->getMessage(),
                'reason' => $failure->getMessage(),
            ]);
        }
    }

    /**
     * @param  list<CostLedger>  $rows
     * @return list<string>
     */
    private static function ids(array $rows): array
    {
        return array_map(static fn (CostLedger $row): string => (string) $row->getKey(), $rows);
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
        return 'A imagem foi gerada e guardada, mas o custo não foi registrado. '.self::priceProblem($prompt, $exception)
            .' Ao tentar de novo, o custo é registrado sem gerar a imagem outra vez.';
    }
}
