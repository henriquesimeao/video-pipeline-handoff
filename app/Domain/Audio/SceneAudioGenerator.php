<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use App\Domain\Audio\ElevenLabs\ElevenLabsAccount;
use App\Domain\Audio\ElevenLabs\ElevenLabsClient;
use App\Domain\Audio\ElevenLabs\ElevenLabsException;
use App\Domain\Audio\ElevenLabs\Subscription;
use App\Domain\Audio\ElevenLabs\TtsRequest;
use App\Domain\Audio\ElevenLabs\TtsResult;
use App\Domain\Costs\BudgetCheck;
use App\Domain\Costs\CostEstimator;
use App\Domain\Costs\CostRecorder;
use App\Domain\Costs\QuotaCheck;
use App\Domain\Costs\QuotaGate;
use App\Domain\Costs\UsdFormat;
use App\Domain\Costs\VideoBudget;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoStatus;
use App\Exceptions\MissingPriceException;
use App\Jobs\Audio\GenerateSceneAudio;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\ScriptRevision;
use App\Models\Video;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Produces the audio of one scene step (`audio` step with a `scene_key`), as run by
 * {@see GenerateSceneAudio}:
 *
 * 1. a `done` step is left alone;
 * 2. reuse (decisions 56, 63; skipped when forced): a pair of assets with the request's input hash and files on
 *    disk → this video gets assets pointing to the same files, no call, no cost, step `done`;
 * 3. budget gate ({@see VideoBudget::checkStep()}, the step counted once) → not allowed: step `paused`, video
 *    `paused_budget`, reason in `error`;
 * 4. quota gate, serialised per provider with a lock around the check and marking the step `running`: the
 *    account's credits (cached 30 s) must cover this scene plus the credits of the other audio steps running now;
 *    not allowed → same pause with the quota reason;
 * 5. the ElevenLabs call, then files first, and assets + `cost_ledger` row + step `done` in one transaction
 *    (decision 64: credits at the `tts-credit` price). If recording the cost fails after the paid call, the files and
 *    assets are kept and the step is `failed`; «Tentar de novo» then records the cost without calling again;
 * 6. completion ({@see NarrationAssembler}).
 *
 * ElevenLabs failures are thrown to the job, which retries the retryable ones and otherwise calls {@see fail()}.
 */
final readonly class SceneAudioGenerator
{
    public const string PROVIDER = 'elevenlabs';

    public const string SKU = 'tts-credit';

    public const string UNIT_BASE = 'credits';

    public const string OPERATION = 'tts';

    public const string QUOTA_LOCK = 'quota:elevenlabs';

    /** Decision 63: request ids of audio generated longer ago are not sent for stitching. */
    public const int REQUEST_ID_MAX_AGE_SECONDS = 7_200;

    /**
     * A `running` step older than this is a crashed attempt (the job timeout is 180 s), not a call in flight:
     * it no longer counts in the quota check and its own retry may run it again.
     */
    public const int STALE_RUNNING_SECONDS = 200;

    private const int QUOTA_LOCK_SECONDS = 60;

    private const int QUOTA_LOCK_WAIT_SECONDS = 30;

    public function __construct(
        private ElevenLabsClient $client,
        private ElevenLabsAccount $account,
        private CostEstimator $estimator,
        private CostRecorder $recorder,
        private VideoBudget $budget,
        private QuotaGate $quotaGate,
        private SceneAudioAssets $assets,
        private NarrationAssembler $narration,
    ) {}

    /**
     * @param  bool  $force  «Refazer áudio»: never reuse, always generate new files
     *
     * @throws ElevenLabsException from the subscription or synthesis call (the job decides about retries)
     * @throws LockTimeoutException when the quota lock is busy for too long
     */
    public function generate(PipelineStep $step, bool $force = false): void
    {
        $step->refresh();

        if ($step->status === PipelineStepStatus::Done || $step->step !== PipelineStepName::Audio || $step->scene_key === null) {
            return;
        }

        $video = Video::query()->findOrFail($step->video_id);
        $script = AudioScript::for(ScriptRevision::query()->findOrFail($video->script_revision_id));
        $scene = $script->scenes->find($step->scene_key);

        if ($scene === null) {
            $this->fail($step, sprintf('A cena %s não existe na revisão deste vídeo.', $step->scene_key));

            return;
        }

        if (! $force && $this->reuse($video, $step, $script, $script->request($scene)->inputHash())) {
            $this->narration->completeIfReady($video);

            return;
        }

        $request = $script->request($scene, $this->previousRequestIds($video, $script, $scene));
        $estimate = $this->estimate($step, $request);
        if ($estimate === null) {
            return;
        }

        $budget = $this->budget->checkStep($step, $estimate);
        if (! $budget->allowed) {
            $this->pause($step, $video, self::budgetReason($budget));

            return;
        }

        if (! $this->passQuotaAndStart($step, $video, $request->credits, $estimate)) {
            return;
        }

        $result = $this->client->synthesize($request);
        $this->account->forget();

        $this->store($video, $step, $script, $scene, $request, $result);
        $this->narration->completeIfReady($video);
    }

    /**
     * A retryable failure: the step waits for the job's next attempt (`pending`, counted in the budget).
     */
    public function retrying(PipelineStep $step, ElevenLabsException $exception, int $attempt, int $delaySeconds): void
    {
        $this->update($step, [
            'status' => PipelineStepStatus::Pending,
            'error' => AudioErrorMessage::retrying($exception, $attempt, $delaySeconds),
            'finished_at' => null,
        ]);
    }

    /**
     * Final failure of the step (the video stays `producing`; «Tentar de novo» resets it).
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
     * Credits of the scene of an audio step, as {@see AudioScript::credits()} (0 when the scene is gone).
     */
    public function creditsFor(PipelineStep $step): int
    {
        if ($step->scene_key === null) {
            return 0;
        }

        $video = Video::query()->find($step->video_id);
        $revision = $video === null ? null : ScriptRevision::query()->find($video->script_revision_id);
        if ($revision === null) {
            return 0;
        }

        $script = AudioScript::for($revision);
        $scene = $script->scenes->find($step->scene_key);

        return $scene === null ? 0 : $script->credits($scene);
    }

    /**
     * Credits of the audio steps running now (calls in flight), except `$except`.
     */
    public function runningCredits(?PipelineStep $except = null): int
    {
        $steps = PipelineStep::query()
            ->where('step', PipelineStepName::Audio)
            ->where('status', PipelineStepStatus::Running)
            ->where('started_at', '>=', now()->subSeconds(self::STALE_RUNNING_SECONDS))
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except?->getKey()))
            ->get();

        return (int) $steps->sum(fn (PipelineStep $step): int => $this->creditsFor($step));
    }

    /**
     * Request ids for stitching (decisions 51 and 63): of the scenes right before this one, newest last, at most 3,
     * stopping at the first scene without audio, without a request id or generated more than 2 hours ago.
     *
     * @return list<string>
     */
    public function previousRequestIds(Video $video, AudioScript $script, ScriptScene $scene): array
    {
        if (! $script->stitching()) {
            return [];
        }

        $oldest = CarbonImmutable::now()->subSeconds(self::REQUEST_ID_MAX_AGE_SECONDS);
        $ids = [];

        for ($back = 1; $back <= TtsRequest::MAX_PREVIOUS_REQUEST_IDS; $back++) {
            $previous = $script->scenes->at($scene->index - $back);
            $audio = $previous === null ? null : $this->assets->latest($video, $previous->sceneId, AssetType::Audio);
            $requestId = $audio === null ? null : (SceneAudioAssets::meta($audio)['request_id'] ?? null);
            $generatedAt = $audio === null ? null : $this->assets->generatedAt($audio);

            if (! is_string($requestId) || $requestId === '' || $generatedAt === null || $generatedAt->lt($oldest)) {
                break;
            }

            array_unshift($ids, $requestId);
        }

        return $ids;
    }

    /**
     * @return bool whether the step was handled without calling the API (done, or failed because its cost could
     *              not be recorded)
     */
    private function reuse(Video $video, PipelineStep $step, AudioScript $script, string $inputHash): bool
    {
        $sceneKey = (string) $step->scene_key;
        $pair = $this->assets->findReusable($inputHash, $video, $sceneKey);

        if ($pair === null) {
            return false;
        }

        if ($pair->audio->video_id === $video->getKey()) {
            return $this->completeOwnPair($video, $step, $script, $pair);
        }

        $removed = DB::transaction(function () use ($video, $step, $sceneKey, $pair): array {
            $removed = $this->assets->attachReused($video, $step, $sceneKey, $pair);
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
     * The video already has this scene's files (e.g. the cost could not be recorded after the call): the step is
     * done, recording the cost first when this step generated them and no ledger row exists yet.
     */
    private function completeOwnPair(Video $video, PipelineStep $step, AudioScript $script, SceneAssetPair $pair): bool
    {
        $meta = SceneAudioAssets::meta($pair->audio);
        $generatedHere = $pair->audio->pipeline_step_id === $step->getKey() && ($meta['reused_from_asset_id'] ?? null) === null;
        $credits = $meta['billed_credits'] ?? null;

        try {
            DB::transaction(function () use ($video, $step, $script, $generatedHere, $credits): void {
                if ($generatedHere && is_int($credits) && CostLedger::query()->where('pipeline_step_id', $step->getKey())->doesntExist()) {
                    $this->recordCost($script, $video, $step, $credits);
                }

                $this->update($step, ['status' => PipelineStepStatus::Done, 'error' => null, 'finished_at' => now()]);
            });
        } catch (MissingPriceException|InvalidArgumentException $exception) {
            // Still handled: never pay for the same audio twice. Completion sees the failed step and waits.
            $this->fail($step, self::costNotRecorded($exception));
        }

        return true;
    }

    /**
     * Estimate in USD of the scene's credits; null (step failed) when there is no usable price.
     */
    private function estimate(PipelineStep $step, TtsRequest $request): ?string
    {
        try {
            return $this->estimator->estimate(self::PROVIDER, self::SKU, $request->credits, expectedBase: self::UNIT_BASE);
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
        return Cache::lock(self::QUOTA_LOCK, self::QUOTA_LOCK_SECONDS)->block(
            self::QUOTA_LOCK_WAIT_SECONDS,
            function () use ($step, $video, $credits, $estimate): bool {
                $step->refresh();

                // A duplicate job of the same step: the other one is calling now or already finished.
                if ($step->status === PipelineStepStatus::Done || $this->isInFlight($step)) {
                    return false;
                }

                $subscription = $this->account->subscription(ElevenLabsAccount::JOB_MAX_AGE_SECONDS);
                $others = $this->runningCredits($step);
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
            && CarbonImmutable::instance($startedAt)->gte(now()->subSeconds(self::STALE_RUNNING_SECONDS));
    }

    /**
     * pt_BR pause reason when the account cannot cover the scene, null when it can (decision 60).
     */
    private function quotaReason(Subscription $subscription, int $credits, int $others): ?string
    {
        $quota = ElevenLabsAccount::quota($subscription);

        if ($quota === null) {
            $shortfall = max(0, $subscription->characterCount + $credits + $others - $subscription->characterLimit);

            return $shortfall === 0 ? null : sprintf(
                '%s faltam %s créditos (usados %s de %s) e a ElevenLabs não informou a renovação do ciclo, então não '
                .'há como liberar créditos extras: verifique o plano da conta.',
                PauseReason::Quota->prefix(),
                UsdFormat::credits($shortfall),
                UsdFormat::credits($subscription->characterCount),
                UsdFormat::credits($subscription->characterLimit),
            );
        }

        $check = $this->quotaGate->check($quota, $credits + $others);

        return $check->allowed ? null : self::quotaShortfallReason($check, $credits, $others);
    }

    public static function quotaShortfallReason(QuotaCheck $check, int $credits, int $others): string
    {
        return sprintf(
            '%s esta cena precisa de %s créditos e faltam %s no ciclo atual (usados %s de %s, extras aprovados %s, '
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

    public static function budgetReason(BudgetCheck $check): string
    {
        return sprintf(
            '%s o total previsto (%s) passa do limite (%s, %s). Aprove um novo teto para continuar.',
            PauseReason::Budget->prefix(),
            UsdFormat::usd($check->projectedTotalUsd, 4),
            UsdFormat::usd($check->limitUsd, 2),
            $check->limitSource === BudgetCheck::LIMIT_FROM_APPROVAL ? 'teto aprovado' : 'orçamento do canal',
        );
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
     * Files first; then assets + ledger row + step `done` in one transaction. A failure to record the cost keeps the
     * files and assets (the call was paid) and fails the step.
     */
    private function store(Video $video, PipelineStep $step, AudioScript $script, ScriptScene $scene, TtsRequest $request, TtsResult $result): void
    {
        $files = SceneAudioFiles::write($scene, $request, $result);
        $sceneKey = $scene->sceneId;
        $inputHash = $request->inputHash();

        $audio = [
            'path' => $files->audioPath,
            'checksum' => $files->audioChecksum,
            'meta' => [
                'duration_ms' => $files->durationMs,
                'sample_rate' => TtsResult::SAMPLE_RATE,
                'request_id' => $result->requestId,
                'billed_characters' => $result->billedCharacters,
                'billed_credits' => $result->billedCredits,
                'model_id' => $request->modelId,
                'reused_from_asset_id' => null,
            ],
        ];
        $alignment = [
            'path' => $files->alignmentPath,
            'checksum' => $files->alignmentChecksum,
            'meta' => ['has_alignment' => $files->hasAlignment],
        ];

        try {
            $removed = DB::transaction(function () use ($video, $step, $script, $sceneKey, $inputHash, $audio, $alignment, $result): array {
                $removed = $this->assets->attach($video, $step, $sceneKey, $inputHash, $audio, $alignment);
                $this->recordCost($script, $video, $step, $result->billedCredits);
                $this->update($step, ['status' => PipelineStepStatus::Done, 'error' => null, 'finished_at' => now()]);

                return $removed;
            });
        } catch (MissingPriceException|InvalidArgumentException $exception) {
            $removed = DB::transaction(function () use ($video, $step, $sceneKey, $inputHash, $audio, $alignment, $exception): array {
                $removed = $this->assets->attach($video, $step, $sceneKey, $inputHash, $audio, $alignment);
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
    private function recordCost(AudioScript $script, Video $video, PipelineStep $step, int $credits): void
    {
        $this->recorder->record(
            self::PROVIDER, self::SKU, self::OPERATION, $credits, $script->channel, $video, $step,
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

    public static function missingPrice(): string
    {
        return sprintf('Sem preço vigente %s/%s: cadastre-o em Preços e use «Tentar de novo».', self::PROVIDER, self::SKU);
    }

    public static function priceNotInCredits(): string
    {
        return sprintf(
            'O preço vigente %s/%s não é por créditos (decisão 64): cadastre um preço com unidade como «1k credits».',
            self::PROVIDER,
            self::SKU,
        );
    }

    private static function costNotRecorded(MissingPriceException|InvalidArgumentException $exception): string
    {
        $reason = $exception instanceof MissingPriceException ? self::missingPrice() : self::priceNotInCredits();

        return 'O áudio foi gerado e guardado, mas o custo não foi registrado. '.$reason
            .' Ao tentar de novo, o custo é registrado sem gerar o áudio outra vez.';
    }
}
