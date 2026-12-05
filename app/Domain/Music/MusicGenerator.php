<?php

declare(strict_types=1);

namespace App\Domain\Music;

use App\Domain\Audio\ElevenLabs\ElevenLabsAccount;
use App\Domain\Audio\ElevenLabs\ElevenLabsException;
use App\Domain\Audio\ElevenLabs\Subscription;
use App\Domain\Audio\PauseReason;
use App\Domain\Audio\SceneAudioGenerator;
use App\Domain\Costs\CostEstimator;
use App\Domain\Costs\CostRecorder;
use App\Domain\Costs\QuotaGate;
use App\Domain\Costs\UsdFormat;
use App\Domain\Costs\VideoBudget;
use App\Domain\Production\ElevenLabsInFlight;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoStatus;
use App\Exceptions\MissingPriceException;
use App\Jobs\Music\GenerateMusic;
use App\Models\Asset;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\Video;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Produces the background track of a video (its `music` step), as run by {@see GenerateMusic}.
 * Same gates and bookkeeping as the scene audio ({@see SceneAudioGenerator}):
 *
 * 1. a `done` step is left alone;
 * 2. reuse (skipped by «Refazer trilha», {@see markRedo()}): a music asset of a video of the same channel with the
 *    track's input hash and an intact file on disk (sha256 = `assets.checksum`) → this video gets an asset pointing
 *    to the same file, no call, no cost, step `done`;
 * 3. budget gate ({@see VideoBudget::checkStep()}, the step counted once) → not allowed: step `paused`, video
 *    `paused_budget`, reason in `error` (prefix {@see PauseReason::Budget});
 * 4. quota gate under the same lock as the audio (`quota:elevenlabs`, same lifetime and wait, subscription read with
 *    the same 10 s timeout inside it): the account's credits (cached 30 s) must cover the track plus the credits of
 *    the audio and music steps running now ({@see ElevenLabsInFlight}, decisions 60 and 80); not allowed → same
 *    pause with the {@see PauseReason::Quota} reason;
 * 5. the ElevenLabs call, then the file first, and `cost_ledger` row (credits at the `music-credit` price) + asset
 *    (with `meta.ledger_id`) + step `done` in one transaction. If recording the cost fails after the paid call, the
 *    file and asset are kept (`ledger_id` null) and the step is `failed`; trying again records the cost without
 *    calling again. "Already recorded" means the asset's own ledger row, never any row of the step;
 * 6. a 200 answer that is not real audio ({@see InvalidMusicResponse}) is not retried: its cost is recorded
 *    (conservatively, the call may have been billed), no asset is created and the step is `failed`.
 *
 * In-flight credits: when a step becomes `running`, the credits it was checked with are kept in the cache
 * ({@see self::runningCreditsKey()}) and {@see runningCredits()} counts those, not a value recomputed from the
 * current config.
 *
 * ElevenLabs failures are thrown to the job, which retries the retryable ones and otherwise calls {@see fail()}.
 *
 * Accepted risk: a worker that dies after the paid call and before the transaction (crash, timeout) leaves the step
 * `running`; once stale, the redelivered job calls (and pays) again.
 */
final readonly class MusicGenerator
{
    public const string PROVIDER = 'elevenlabs';

    public const string SKU = 'music-credit';

    public const string UNIT_BASE = 'credits';

    public const string OPERATION = 'music';

    /** Lifetime of a «Refazer trilha» intent ({@see markRedo()}). */
    public const int REDO_MARKER_SECONDS = 7 * 24 * 3_600;

    public function __construct(
        private ElevenLabsMusicClient $client,
        private ElevenLabsAccount $account,
        private CostEstimator $estimator,
        private CostRecorder $recorder,
        private VideoBudget $budget,
        private QuotaGate $quotaGate,
        private MusicAssets $assets,
        private ElevenLabsInFlight $inFlight,
    ) {}

    /**
     * @param  bool  $force  «Refazer trilha»: skip the reuse and generate a new track (also when the step's redo
     *                       marker is set: the intent survives a failed attempt until a new track is stored)
     *
     * @throws ElevenLabsException from the subscription or compose call (the job decides about retries)
     * @throws LockTimeoutException when the quota lock is busy for too long
     */
    public function generate(PipelineStep $step, bool $force = false): void
    {
        $step->refresh();

        if ($step->status === PipelineStepStatus::Done || $step->step !== PipelineStepName::Music) {
            return;
        }

        $force = $force || self::hasRedo($step);
        $video = Video::query()->findOrFail($step->video_id);
        $track = MusicTrack::for($video);

        if ($track === null) {
            $this->fail($step, 'A revisão deste vídeo não tem «music»: não há trilha a gerar.');

            return;
        }

        $inputHash = $track->inputHash();

        if (! $force && $this->reuse($video, $step, $track, $inputHash)) {
            return;
        }

        $credits = $track->credits();
        $estimate = $this->estimate($step, $credits);
        if ($estimate === null) {
            return;
        }

        $budget = $this->budget->checkStep($step, $estimate);
        if (! $budget->allowed) {
            $this->pause($step, $video, SceneAudioGenerator::budgetReason($budget));

            return;
        }

        if (! $this->passQuotaAndStart($step, $video, $credits, $estimate)) {
            return;
        }

        $music = $this->compose($step, $video, $track, $credits);
        if ($music === null) {
            return;
        }

        $this->store($video, $step, $track, $inputHash, $music, $credits);
    }

    /**
     * The paid call. A 200 answer that is not audio records its cost and fails the step (null returned).
     *
     * @throws ElevenLabsException other failures, for the job
     */
    private function compose(PipelineStep $step, Video $video, MusicTrack $track, int $credits): ?ComposedMusic
    {
        try {
            $music = $this->client->compose($track->prompt, $track->settings->lengthMs, $track->settings);
        } catch (InvalidMusicResponse $exception) {
            $this->account->forget();
            $message = 'A ElevenLabs respondeu sem uma trilha MP3 válida; nada foi guardado. ';

            try {
                DB::transaction(function () use ($track, $video, $step, $credits, $message, $exception): void {
                    $this->recordCost($track, $video, $step, $credits);
                    $this->fail($step, $message.'O custo da chamada foi registrado por precaução (ela pode ter sido '
                        .'cobrada). Tente de novo. '.MusicErrorMessage::detailOf($exception));
                });
            } catch (MissingPriceException|InvalidArgumentException $costException) {
                $reason = $costException instanceof MissingPriceException ? self::missingPrice() : self::priceNotInCredits();
                $this->fail($step, $message.'O custo da chamada não pôde ser registrado: '.$reason.' '
                    .MusicErrorMessage::detailOf($exception));
            }

            return null;
        }

        $this->account->forget();

        return $music;
    }

    /**
     * A retryable failure: the step waits for the job's next attempt (`pending`, counted in the budget).
     */
    public function retrying(PipelineStep $step, ElevenLabsException $exception, int $attempt, int $delaySeconds): void
    {
        $this->update($step, [
            'status' => PipelineStepStatus::Pending,
            'error' => MusicErrorMessage::retrying($exception, $attempt, $delaySeconds),
            'finished_at' => null,
        ]);
    }

    /**
     * Final failure of the step (the video stays as it is).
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
     * Credits of a music step's track (0 when its revision has no `music`).
     */
    public function creditsFor(PipelineStep $step): int
    {
        return ElevenLabsInFlight::musicCredits($step);
    }

    /**
     * Credits of the music steps running now (calls in flight), except `$except`: the credits each was checked with
     * when it started, or its current track's credits when that reading is gone from the cache. The quota gate
     * counts the audio in flight too ({@see ElevenLabsInFlight::total()}).
     */
    public function runningCredits(?PipelineStep $except = null): int
    {
        return $this->inFlight->music($except);
    }

    /**
     * Cache key holding the credits a running music step was checked with.
     */
    public static function runningCreditsKey(PipelineStep $step): string
    {
        return 'music:running-credits:'.$step->getKey();
    }

    /**
     * Credits of a music step's track (0 when its revision has no `music`), without an instance.
     */
    public static function creditsOfStep(PipelineStep $step): int
    {
        return ElevenLabsInFlight::musicCredits($step);
    }

    /**
     * Records the «Refazer trilha» intent of the step: until a new track is stored, attempts never reuse.
     */
    public static function markRedo(PipelineStep $step): void
    {
        Cache::put(self::redoKey($step), true, self::REDO_MARKER_SECONDS);
    }

    public static function hasRedo(PipelineStep $step): bool
    {
        return Cache::get(self::redoKey($step)) === true;
    }

    private static function clearRedo(PipelineStep $step): void
    {
        Cache::forget(self::redoKey($step));
    }

    private static function redoKey(PipelineStep $step): string
    {
        return 'music:redo:'.$step->getKey();
    }

    /**
     * pt_BR pause reason when the account cannot cover the track plus the calls in flight, null when it can.
     */
    public function quotaReason(Subscription $subscription, int $credits, int $others): ?string
    {
        $quota = ElevenLabsAccount::quota($subscription);

        if ($quota === null) {
            $shortfall = max(0, $subscription->characterCount + $credits + $others - $subscription->characterLimit);

            return $shortfall === 0 ? null : sprintf(
                '%s faltam %s créditos para a trilha musical (usados %s de %s) e a ElevenLabs não informou a renovação '
                .'do ciclo, então não há como liberar créditos extras: verifique o plano da conta.',
                PauseReason::Quota->prefix(),
                UsdFormat::credits($shortfall),
                UsdFormat::credits($subscription->characterCount),
                UsdFormat::credits($subscription->characterLimit),
            );
        }

        $check = $this->quotaGate->check($quota, $credits + $others);

        return $check->allowed ? null : sprintf(
            '%s a trilha musical precisa de %s créditos e faltam %s no ciclo atual (usados %s de %s, extras aprovados %s, '
            .'em geração agora %s). Libere créditos extras para continuar.',
            PauseReason::Quota->prefix(),
            UsdFormat::credits($credits),
            UsdFormat::credits($check->shortfall),
            UsdFormat::credits($check->used),
            UsdFormat::credits($check->limit),
            UsdFormat::credits($check->approvedExtra),
            UsdFormat::credits($others),
        );
    }

    public static function missingPrice(): string
    {
        return sprintf('Sem preço vigente %s/%s: cadastre-o em Preços e tente de novo.', self::PROVIDER, self::SKU);
    }

    public static function priceNotInCredits(): string
    {
        return sprintf(
            'O preço vigente %s/%s não é por créditos (decisão 80): cadastre um preço com unidade como «1k credits».',
            self::PROVIDER,
            self::SKU,
        );
    }

    /**
     * @return bool whether the step was handled without calling the API (done, or failed because its cost could
     *              not be recorded)
     */
    private function reuse(Video $video, PipelineStep $step, MusicTrack $track, string $inputHash): bool
    {
        $source = $this->assets->findReusable($inputHash, $track->channel, $video);

        if ($source === null) {
            return false;
        }

        if ($source->video_id === $video->getKey()) {
            return $this->completeOwnAsset($video, $step, $track, $source);
        }

        $removed = DB::transaction(function () use ($video, $step, $source): array {
            $removed = $this->assets->attachReused($video, $step, $source);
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
     * The video already has this track (e.g. the cost could not be recorded after the call): the step is done,
     * recording the cost first when this step generated the asset and the asset has no ledger row of its own yet.
     */
    private function completeOwnAsset(Video $video, PipelineStep $step, MusicTrack $track, Asset $asset): bool
    {
        $meta = MusicAssets::meta($asset);
        $generatedHere = $asset->pipeline_step_id === $step->getKey() && ($meta['reused_from_asset_id'] ?? null) === null;
        $credits = $meta['billed_credits'] ?? null;

        try {
            DB::transaction(function () use ($video, $step, $track, $asset, $meta, $generatedHere, $credits): void {
                if ($generatedHere && is_int($credits) && ! self::costRecordedFor($asset, $meta)) {
                    $ledger = $this->recordCost($track, $video, $step, $credits);
                    $asset->forceFill(['meta' => [...$meta, 'ledger_id' => $ledger->getKey()]])->save();
                }

                $this->update($step, ['status' => PipelineStepStatus::Done, 'error' => null, 'finished_at' => now()]);
            });
        } catch (MissingPriceException|InvalidArgumentException $exception) {
            // Still handled: never pay for the same track twice.
            $this->fail($step, self::costNotRecorded($exception));
        }

        return true;
    }

    /**
     * Whether the generation behind `$asset` has its ledger row: `meta.ledger_id` pointing to an existing row.
     *
     * @param  array<string, mixed>  $meta
     */
    private static function costRecordedFor(Asset $asset, array $meta): bool
    {
        $ledgerId = $meta['ledger_id'] ?? null;

        return is_string($ledgerId) && $ledgerId !== ''
            && CostLedger::query()->whereKey($ledgerId)->where('pipeline_step_id', $asset->pipeline_step_id)->exists();
    }

    private function estimate(PipelineStep $step, int $credits): ?string
    {
        try {
            return $this->estimator->estimate(self::PROVIDER, self::SKU, $credits, expectedBase: self::UNIT_BASE);
        } catch (MissingPriceException) {
            $this->fail($step, self::missingPrice());
        } catch (InvalidArgumentException) {
            $this->fail($step, self::priceNotInCredits());
        }

        return null;
    }

    /**
     * @return bool whether the step is now `running` and the call may be made
     *
     * @throws ElevenLabsException
     * @throws LockTimeoutException
     */
    private function passQuotaAndStart(PipelineStep $step, Video $video, int $credits, string $estimate): bool
    {
        return Cache::lock(SceneAudioGenerator::QUOTA_LOCK, SceneAudioGenerator::QUOTA_LOCK_SECONDS)->block(
            GenerateMusic::QUOTA_LOCK_WAIT_SECONDS,
            function () use ($step, $video, $credits, $estimate): bool {
                $step->refresh();

                // A duplicate job of the same step: the other one is calling now or already finished.
                if ($step->status === PipelineStepStatus::Done || $this->isInFlight($step)) {
                    return false;
                }

                $subscription = $this->account->subscription(ElevenLabsAccount::JOB_MAX_AGE_SECONDS, ElevenLabsAccount::JOB_TIMEOUT_SECONDS);
                // Audio and music calls in flight spend the same account credits (decision 80).
                $others = $this->inFlight->total($step);
                $reason = $this->quotaReason($subscription, $credits, $others);

                if ($reason !== null) {
                    $this->pause($step, $video, $reason);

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
                Cache::put(self::runningCreditsKey($step), $credits, GenerateMusic::STALE_RUNNING_SECONDS + 60);

                return true;
            },
        );
    }

    private function isInFlight(PipelineStep $step): bool
    {
        $startedAt = $step->getAttribute('started_at');

        return $step->status === PipelineStepStatus::Running
            && $startedAt instanceof \DateTimeInterface
            && CarbonImmutable::instance($startedAt)->gte(now()->subSeconds(GenerateMusic::STALE_RUNNING_SECONDS));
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
     * File first; then ledger row + asset (pointing to that row) + step `done` in one transaction. A failure to
     * record the cost keeps the file and asset (the call was paid, `ledger_id` null) and fails the step.
     */
    private function store(Video $video, PipelineStep $step, MusicTrack $track, string $inputHash, ComposedMusic $music, int $credits): void
    {
        $file = $this->assets->write($inputHash, $music->bytes, $track->settings->extension());
        $meta = [
            'prompt' => $track->prompt,
            'model' => $track->settings->modelId,
            'length_ms' => $track->settings->lengthMs,
            'format' => $track->settings->outputFormat,
            'mime' => $music->mime,
            'request_id' => $music->requestId,
            'billed_credits' => $credits,
            'ledger_id' => null,
            'reused_from_asset_id' => null,
        ];

        try {
            $removed = DB::transaction(function () use ($video, $step, $track, $inputHash, $file, $meta, $credits): array {
                $ledger = $this->recordCost($track, $video, $step, $credits);
                $removed = $this->assets->attach(
                    $video, $step, $inputHash, $file['path'], $file['checksum'], [...$meta, 'ledger_id' => $ledger->getKey()],
                );
                $this->update($step, ['status' => PipelineStepStatus::Done, 'error' => null, 'finished_at' => now()]);

                return $removed;
            });
        } catch (MissingPriceException|InvalidArgumentException $exception) {
            $removed = DB::transaction(function () use ($video, $step, $inputHash, $file, $meta, $exception): array {
                $removed = $this->assets->attach($video, $step, $inputHash, $file['path'], $file['checksum'], $meta);
                $this->fail($step, self::costNotRecorded($exception));

                return $removed;
            });
        }

        // A new track is stored either way: a pending «Refazer trilha» is done.
        self::clearRedo($step);
        $this->assets->deleteUnreferencedFiles($removed);
    }

    /**
     * @throws MissingPriceException
     * @throws InvalidArgumentException
     */
    private function recordCost(MusicTrack $track, Video $video, PipelineStep $step, int $credits): CostLedger
    {
        return $this->recorder->record(
            self::PROVIDER, self::SKU, self::OPERATION, $credits, $track->channel, $video, $step,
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

    private static function costNotRecorded(MissingPriceException|InvalidArgumentException $exception): string
    {
        $reason = $exception instanceof MissingPriceException ? self::missingPrice() : self::priceNotInCredits();

        return 'A trilha foi gerada e guardada, mas o custo não foi registrado. '.$reason
            .' Ao tentar de novo, o custo é registrado sem gerar a trilha outra vez.';
    }
}
