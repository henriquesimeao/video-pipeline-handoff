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
 * 2. reuse: a music asset of a video of the same channel with the track's input hash and its file on disk → this
 *    video gets an asset pointing to the same file, no call, no cost, step `done`;
 * 3. budget gate ({@see VideoBudget::checkStep()}, the step counted once) → not allowed: step `paused`, video
 *    `paused_budget`, reason in `error` (prefix {@see PauseReason::Budget});
 * 4. quota gate under the same lock as the audio (`quota:elevenlabs`): the account's credits (cached 30 s) must cover
 *    the track plus the credits of the audio and music steps running now (decisions 60 and 80); not allowed → same
 *    pause with the {@see PauseReason::Quota} reason;
 * 5. the ElevenLabs call, then the file first, and asset + `cost_ledger` row (credits at the `music-credit` price)
 *    + step `done` in one transaction. If recording the cost fails after the paid call, the file and asset are kept
 *    and the step is `failed`; trying again records the cost without calling again.
 *
 * ElevenLabs failures are thrown to the job, which retries the retryable ones and otherwise calls {@see fail()}.
 */
final readonly class MusicGenerator
{
    public const string PROVIDER = 'elevenlabs';

    public const string SKU = 'music-credit';

    public const string UNIT_BASE = 'credits';

    public const string OPERATION = 'music';

    private const int QUOTA_LOCK_SECONDS = 60;

    private const int QUOTA_LOCK_WAIT_SECONDS = 30;

    public function __construct(
        private ElevenLabsMusicClient $client,
        private ElevenLabsAccount $account,
        private CostEstimator $estimator,
        private CostRecorder $recorder,
        private VideoBudget $budget,
        private QuotaGate $quotaGate,
        private MusicAssets $assets,
        private SceneAudioGenerator $audio,
    ) {}

    /**
     * @throws ElevenLabsException from the subscription or compose call (the job decides about retries)
     * @throws LockTimeoutException when the quota lock is busy for too long
     */
    public function generate(PipelineStep $step): void
    {
        $step->refresh();

        if ($step->status === PipelineStepStatus::Done || $step->step !== PipelineStepName::Music) {
            return;
        }

        $video = Video::query()->findOrFail($step->video_id);
        $track = MusicTrack::for($video);

        if ($track === null) {
            $this->fail($step, 'A revisão deste vídeo não tem «music»: não há trilha a gerar.');

            return;
        }

        $inputHash = $track->inputHash();

        if ($this->reuse($video, $step, $track, $inputHash)) {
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

        $music = $this->client->compose($track->prompt, $track->settings->lengthMs, $track->settings);
        $this->account->forget();

        $this->store($video, $step, $track, $inputHash, $music, $credits);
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
        $video = Video::query()->find($step->video_id);

        return $video === null ? 0 : (MusicTrack::for($video)?->credits() ?? 0);
    }

    /**
     * Credits of the music steps running now (calls in flight), except `$except`.
     */
    public function runningCredits(?PipelineStep $except = null): int
    {
        $steps = PipelineStep::query()
            ->where('step', PipelineStepName::Music)
            ->where('status', PipelineStepStatus::Running)
            ->where('started_at', '>=', now()->subSeconds(SceneAudioGenerator::STALE_RUNNING_SECONDS))
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except?->getKey()))
            ->get();

        return (int) $steps->sum(fn (PipelineStep $step): int => $this->creditsFor($step));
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
     * recording the cost first when this step generated it and no ledger row exists yet.
     */
    private function completeOwnAsset(Video $video, PipelineStep $step, MusicTrack $track, Asset $asset): bool
    {
        $meta = MusicAssets::meta($asset);
        $generatedHere = $asset->pipeline_step_id === $step->getKey() && ($meta['reused_from_asset_id'] ?? null) === null;
        $credits = $meta['billed_credits'] ?? null;

        try {
            DB::transaction(function () use ($video, $step, $track, $generatedHere, $credits): void {
                if ($generatedHere && is_int($credits) && CostLedger::query()->where('pipeline_step_id', $step->getKey())->doesntExist()) {
                    $this->recordCost($track, $video, $step, $credits);
                }

                $this->update($step, ['status' => PipelineStepStatus::Done, 'error' => null, 'finished_at' => now()]);
            });
        } catch (MissingPriceException|InvalidArgumentException $exception) {
            // Still handled: never pay for the same track twice.
            $this->fail($step, self::costNotRecorded($exception));
        }

        return true;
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
        return Cache::lock(SceneAudioGenerator::QUOTA_LOCK, self::QUOTA_LOCK_SECONDS)->block(
            self::QUOTA_LOCK_WAIT_SECONDS,
            function () use ($step, $video, $credits, $estimate): bool {
                $step->refresh();

                // A duplicate job of the same step: the other one is calling now or already finished.
                if ($step->status === PipelineStepStatus::Done || $this->isInFlight($step)) {
                    return false;
                }

                $subscription = $this->account->subscription(ElevenLabsAccount::JOB_MAX_AGE_SECONDS);
                $others = $this->audio->runningCredits() + $this->runningCredits($step);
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

                return true;
            },
        );
    }

    private function isInFlight(PipelineStep $step): bool
    {
        $startedAt = $step->getAttribute('started_at');

        return $step->status === PipelineStepStatus::Running
            && $startedAt instanceof \DateTimeInterface
            && CarbonImmutable::instance($startedAt)->gte(now()->subSeconds(SceneAudioGenerator::STALE_RUNNING_SECONDS));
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
            'reused_from_asset_id' => null,
        ];

        try {
            $removed = DB::transaction(function () use ($video, $step, $track, $inputHash, $file, $meta, $credits): array {
                $removed = $this->assets->attach($video, $step, $inputHash, $file['path'], $file['checksum'], $meta);
                $this->recordCost($track, $video, $step, $credits);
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

        $this->assets->deleteUnreferencedFiles($removed);
    }

    /**
     * @throws MissingPriceException
     * @throws InvalidArgumentException
     */
    private function recordCost(MusicTrack $track, Video $video, PipelineStep $step, int $credits): void
    {
        $this->recorder->record(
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
