<?php

declare(strict_types=1);

namespace App\Domain\Thumbnails;

use App\Domain\Audio\PauseReason;
use App\Domain\Costs\CostMath;
use App\Domain\Visuals\ImageGeneration;
use App\Domain\Visuals\SceneImageMarkers;
use App\Domain\Visuals\ScenePlan;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoStatus;
use App\Exceptions\MissingPriceException;
use App\Jobs\Thumbnails\ComposeThumbnail;
use App\Jobs\Visuals\GenerateThumbnailArt;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Bus\UniqueLock;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * The thumbnail of a video (decisions 73, 99): one `thumbnail` step without scene, created by «Produzir» with the
 * other steps (it does not wait for the audio). Its job makes **one** Gemini art ({@see GenerateThumbnailArt}, queue
 * `visual`, like a scene image: reuse by input hash, budget gate, cost by tokens) and then composes it in **three**
 * layouts ({@see ComposeThumbnail}, queue `render`, free). The owner picks one of the options («Escolher»,
 * `videos.thumbnail_asset_id`), edits the text («Editar texto»: recomposes only, no cost) or asks for a new art
 * («Refazer arte»).
 *
 * The step is `done` once the art is stored (its cost is recorded then and counted once in the budget); the options
 * are composed after that, and a composition failure marks the step `failed`. While the art job is queued or running,
 * or the composition is queued or running, the step is busy ({@see isBusy()}) and the actions are refused.
 *
 * Steps are never deleted and recreated (assets and ledger rows point to them): redoing resets the status. The art
 * job is queued only when the step has no queued marker ({@see SceneImageMarkers}, shared with the scene images); the
 * composition is unique per step, so its lock is checked before dispatching.
 */
final readonly class ThumbnailProduction
{
    public function __construct(
        private ThumbnailAssets $assets,
        private ImageGeneration $images,
    ) {}

    /**
     * What «Produzir» will do for the art: its prompt, reuse (an art with the same input hash on disk: estimate 0) and
     * estimate (null without a usable price). The video may be unsaved.
     */
    public function plan(Video $video): ScenePlan
    {
        $prompt = ThumbnailScript::for($video)->prompt();
        $hash = $prompt->inputHash();
        $reused = $this->assets->findReusable($hash, $video) !== null;

        return new ScenePlan(
            prompt: $prompt,
            inputHash: $hash,
            reused: $reused,
            estimatedCostUsd: $reused ? CostMath::amount('0') : $this->estimateOrNull($video),
        );
    }

    /**
     * Creates the video's `thumbnail` step (`pending`, with the art's estimate) and queues its art. Returns the
     * existing step when the video already has one (queued again only while it is `pending`).
     */
    public function start(Video $video): PipelineStep
    {
        $step = $this->step($video) ?? PipelineStep::query()->create([
            'video_id' => $video->getKey(),
            'step' => PipelineStepName::Thumbnail,
            'scene_key' => null,
            'status' => PipelineStepStatus::Pending,
            'attempts' => 0,
            'estimated_cost_usd' => $this->plan($video)->estimatedCostUsd,
        ]);

        if ($step->status === PipelineStepStatus::Pending) {
            $this->dispatchArt($step, false);
        }

        return $step;
    }

    /**
     * «Retomar» (T14d M1): queues the art of a `pending` step that has no queued job, or the composition of a `done`
     * step whose art exists but that has no options and no composition queued.
     *
     * @return bool whether a job was queued
     */
    public function dispatch(Video $video): bool
    {
        $step = $this->step($video);

        if ($step === null) {
            return false;
        }

        if ($step->status === PipelineStepStatus::Pending) {
            return $this->dispatchArt($step, false);
        }

        if ($this->needsComposition($video, $step)) {
            return $this->compose($step);
        }

        return false;
    }

    /**
     * The video's thumbnail step when no job will pick it up: `pending` without a queued art job, or `done` with an
     * art but without options and without a composition queued.
     *
     * @return list<PipelineStep>
     */
    public function stuckSteps(Video $video): array
    {
        $step = $this->step($video);

        if ($step === null) {
            return [];
        }

        $stuck = ($step->status === PipelineStepStatus::Pending && ! $this->isQueued($step))
            || $this->needsComposition($video, $step);

        return $stuck ? [$step] : [];
    }

    /**
     * After a budget approval or «Retomar»: a paused `thumbnail` step (the art pauses only for the budget) back to
     * `pending`, the video back to `producing`, and its art queued again.
     *
     * @return bool whether a job was queued
     */
    public function resume(Video $video, ?PauseReason $reason = null): bool
    {
        $step = $this->step($video);

        if ($step === null || $step->status !== PipelineStepStatus::Paused || $reason === PauseReason::Quota) {
            return false;
        }

        $moved = DB::transaction(function () use ($video, $step): bool {
            $changed = PipelineStep::query()
                ->whereKey($step->getKey())
                ->where('status', PipelineStepStatus::Paused->value)
                ->update(['status' => PipelineStepStatus::Pending->value, 'error' => null]);

            if ($changed !== 1) {
                return false;
            }

            $video->refresh();
            if ($video->status === VideoStatus::PausedBudget) {
                $video->forceFill(['status' => VideoStatus::Producing])->save();
            }

            return true;
        });

        return $moved && $this->dispatchArt($step->refresh(), false);
    }

    /**
     * Estimate of a new art (never reused); null without a usable price.
     */
    public function redoEstimate(PipelineStep $step): ?string
    {
        $video = Video::query()->find($step->video_id);

        return $video === null ? null : $this->estimateOrNull($video);
    }

    /**
     * «Refazer arte»: a new Gemini art (never reused, also on a later retry, until a new art is stored), then the
     * options composed again with the current text. The old art row is replaced (its file stays while another asset
     * uses it).
     *
     * @throws ThumbnailBusy while a job of the step is queued or running (nothing changed)
     * @throws InvalidArgumentException when the step is not a finished thumbnail step
     */
    public function redoArt(PipelineStep $step): void
    {
        $this->assertStep($step, [PipelineStepStatus::Done, PipelineStepStatus::Failed]);
        $this->assertIdle($step);
        $stepId = (string) $step->getKey();

        SceneImageMarkers::markRedo($stepId);
        SceneImageMarkers::clearUnreadable($stepId);

        $step->forceFill([
            'status' => PipelineStepStatus::Pending,
            'error' => null,
            'finished_at' => null,
            'estimated_cost_usd' => $this->redoEstimate($step),
        ])->save();

        $this->dispatchArt($step, true);
    }

    /**
     * «Tentar de novo» on a failed step, with a fresh estimate. The video's art is reused when it is still there (a
     * composition failure composes again without paying), unless a redo is still pending.
     *
     * @throws ThumbnailBusy while a job of the step is queued or running (nothing changed)
     * @throws InvalidArgumentException when the step is not a failed thumbnail step
     */
    public function retry(PipelineStep $step): void
    {
        $this->assertStep($step, [PipelineStepStatus::Failed]);
        $this->assertIdle($step);

        $step->forceFill([
            'status' => PipelineStepStatus::Pending,
            'error' => null,
            'finished_at' => null,
            'estimated_cost_usd' => $this->redoEstimate($step),
        ])->save();

        $this->dispatchArt($step, false);
    }

    /**
     * «Editar texto»: the options composed again with `$text` (at most {@see ThumbnailScript::MAX_EDITED_TEXT}
     * characters), same art, no cost.
     *
     * @throws ThumbnailBusy while a job of the step is queued or running (nothing changed)
     * @throws ThumbnailRefused when the text is empty or too long, or the video has no art
     * @throws InvalidArgumentException when the step is not `done`
     */
    public function editText(PipelineStep $step, string $text): void
    {
        $text = self::validText($text);
        $this->assertStep($step, [PipelineStepStatus::Done]);
        $this->assertIdle($step);

        $video = Video::query()->findOrFail($step->video_id);
        if ($this->assets->usableArt($video) === null) {
            throw new ThumbnailRefused('A thumbnail deste vídeo ainda não tem arte: use «Refazer arte».');
        }

        ComposeThumbnail::dispatch((string) $step->getKey(), $text);
    }

    /**
     * Queues the composition of the step's options with the current text (after a new or reused art).
     *
     * @return bool whether it was queued now (false: one is already queued for the step)
     */
    public function compose(PipelineStep $step): bool
    {
        if ($this->isComposing($step)) {
            return false;
        }

        ComposeThumbnail::dispatch((string) $step->getKey());

        return true;
    }

    /**
     * «Escolher»: `$option` (one of the video's three options) becomes the video's thumbnail.
     *
     * @throws ThumbnailBusy while the options are being composed again (they are about to be replaced)
     * @throws ThumbnailRefused when the asset is not one of the video's current options
     */
    public function choose(Video $video, string $optionId): Asset
    {
        $step = $this->step($video);
        if ($step !== null && $this->isComposing($step)) {
            throw ThumbnailBusy::make();
        }

        return DB::transaction(function () use ($video, $optionId): Asset {
            $locked = Video::query()->whereKey($video->getKey())->lockForUpdate()->firstOrFail();
            $option = Asset::query()->whereKey($optionId)->where('video_id', $locked->getKey())->first();

            if ($option === null || ! ThumbnailAssets::isOption($option)) {
                throw new ThumbnailRefused('Esta opção de thumbnail não existe mais: atualize a página.');
            }

            $locked->forceFill(['thumbnail_asset_id' => $option->getKey()])->save();

            return $option;
        });
    }

    /**
     * The video's `thumbnail` step, if any.
     */
    public function step(Video $video): ?PipelineStep
    {
        return PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Thumbnail)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();
    }

    /**
     * Whether the step's art or options are being made: the art `pending`/`running` or its job queued, or the
     * composition queued or running. The panel disables the actions then.
     */
    public function isBusy(PipelineStep $step): bool
    {
        return in_array($step->status, [PipelineStepStatus::Pending, PipelineStepStatus::Running], true)
            || $this->isQueued($step)
            || $this->isComposing($step);
    }

    /**
     * Whether an art job of the step is queued, waiting a retry or running (its queued marker).
     */
    public function isQueued(PipelineStep $step): bool
    {
        return SceneImageMarkers::isQueued((string) $step->getKey());
    }

    /**
     * Whether a {@see ComposeThumbnail} of the step holds its unique lock (queued, waiting or running). Read without
     * taking the lock, so a concurrent dispatch is never dropped because of this check.
     */
    public function isComposing(PipelineStep $step): bool
    {
        $lock = Cache::lock(UniqueLock::getKey(new ComposeThumbnail((string) $step->getKey())), 1);

        if ($lock instanceof Lock) {
            return $lock->isLocked();
        }

        if (! $lock->get()) {
            return true;
        }

        $lock->release();

        return false;
    }

    /**
     * Frees what says a job of the step is queued (the art marker and the composition lock) after a push failed.
     */
    public function releaseQueued(PipelineStep $step): void
    {
        SceneImageMarkers::clearQueued((string) $step->getKey());
        (new UniqueLock(app(CacheRepository::class)))->release(new ComposeThumbnail((string) $step->getKey()));
    }

    /**
     * The edited text, trimmed, or an exception with the pt_BR reason.
     *
     * @throws ThumbnailRefused
     */
    public static function validText(string $text): string
    {
        $text = trim((string) preg_replace('/[\s\p{Cc}\p{Cf}]+/u', ' ', $text));

        if ($text === '') {
            throw new ThumbnailRefused('O texto da thumbnail não pode ficar vazio.');
        }

        if (mb_strlen($text) > ThumbnailScript::MAX_EDITED_TEXT) {
            throw new ThumbnailRefused(sprintf('O texto da thumbnail tem no máximo %d caracteres.', ThumbnailScript::MAX_EDITED_TEXT));
        }

        return $text;
    }

    private function needsComposition(Video $video, PipelineStep $step): bool
    {
        return $step->status === PipelineStepStatus::Done
            && $this->assets->options($video) === []
            && $this->assets->usableArt($video) !== null
            && ! $this->isComposing($step);
    }

    private function dispatchArt(PipelineStep $step, bool $force): bool
    {
        $stepId = (string) $step->getKey();

        if (! SceneImageMarkers::markQueued($stepId)) {
            return false;
        }

        try {
            GenerateThumbnailArt::dispatch($stepId, $force);
        } catch (Throwable $exception) {
            SceneImageMarkers::clearQueued($stepId);

            throw $exception;
        }

        return true;
    }

    /**
     * @throws ThumbnailBusy
     */
    private function assertIdle(PipelineStep $step): void
    {
        if ($this->isQueued($step) || $this->isComposing($step)) {
            throw ThumbnailBusy::make();
        }
    }

    /**
     * @param  list<PipelineStepStatus>  $statuses
     *
     * @throws InvalidArgumentException
     */
    private function assertStep(PipelineStep $step, array $statuses): void
    {
        $step->refresh();

        if ($step->step !== PipelineStepName::Thumbnail || ! in_array($step->status, $statuses, true)) {
            throw new InvalidArgumentException(sprintf(
                'The thumbnail step %s is "%s"; this needs %s.',
                $step->getKey(),
                $step->status->value,
                implode(' or ', array_map(static fn (PipelineStepStatus $status): string => $status->value, $statuses)),
            ));
        }
    }

    private function estimateOrNull(Video $video): ?string
    {
        try {
            return $this->images->estimateFor(ThumbnailScript::for($video)->prompt());
        } catch (MissingPriceException|InvalidArgumentException) {
            return null;
        }
    }
}
