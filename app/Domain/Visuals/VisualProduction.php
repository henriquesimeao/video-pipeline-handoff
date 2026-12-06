<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Costs\CostMath;
use App\Domain\Render\RenderActivity;
use App\Domain\Render\RenderInProgress;
use App\Domain\Visuals\Gemini\GeminiImageClient;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoStatus;
use App\Exceptions\MissingPriceException;
use App\Jobs\Visuals\GenerateSceneImage;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Scene images of a video (decisions 72, 76, 77, 89): one `visual` step per scene whose `visual.type` is `ai_image`,
 * `ai_video` or `stock`, or a `labeled_diagram` template scene (its illustration; other template and character scenes
 * get no step), generated in parallel on queue `visual`.
 * An image scene with an empty `prompt`/`query` gets a `failed` step with the reason, so it is visible.
 *
 * Steps are never deleted and recreated (assets and ledger rows point to them): redoing resets the status.
 * A step is queued only when it has no queued marker ({@see SceneImageMarkers}): never twice in the queue.
 *
 * Character scenes (decision 104): when the channel has a ready `reference` character, every character scene also gets
 * a `visual` step ({@see CharacterVisuals}: a bank clip, or an image drawn from the character's references). Its clip
 * choice needs the scene's real length, so it is queued only once every scene has its audio ({@see dispatch()} leaves
 * it `pending` until then, {@see stepsWaitingForAudio()}); `VideoAudioCompleted` queues it
 * ({@see dispatchCharacterScenes()}).
 */
final readonly class VisualProduction
{
    public function __construct(
        private GeminiImageClient $client,
        private SceneImageGenerator $generator,
        private SceneImageAssets $assets,
        private RenderActivity $render,
        private CharacterVisuals $characters,
    ) {}

    /**
     * Why the images cannot be generated now (pt_BR); empty when they can. `$thumbnailOnly`: only the thumbnail art
     * needs Gemini (every scene image is reused or there is none), and the message says so (T15b L6).
     *
     * @return list<string>
     */
    public function blockers(bool $thumbnailOnly = false): array
    {
        if ($this->client->hasApiKey()) {
            return [];
        }

        return [$thumbnailOnly ? 'GEMINI_API_KEY não está configurada no .env (arte da thumbnail).' : 'GEMINI_API_KEY não está configurada no .env.'];
    }

    /**
     * The video's scene images in video order, with reuse and estimate (decision 56: reused → estimate 0). Scenes
     * with an empty prompt are not planned (see {@see start()}).
     *
     * @return list<ScenePlan>
     *
     * @throws VisualScriptException when the video's Short is not in its revision
     */
    public function plan(Video $video): array
    {
        $plans = [];
        $script = VisualScript::for($video);

        foreach ($script->prompts as $prompt) {
            $hash = $prompt->inputHash();
            $reused = $this->assets->findReusable($hash, $video, $prompt->sceneId) !== null;

            $plans[$prompt->sceneId] = new ScenePlan(
                prompt: $prompt,
                inputHash: $hash,
                reused: $reused,
                estimatedCostUsd: $reused ? CostMath::amount('0') : $this->estimateOrNull($prompt),
            );
        }

        $choices = $this->characters->choices($video, $script, allowEstimate: true) ?? [];

        foreach ($script->characterScenes as $scene) {
            $choice = $choices[$scene->sceneId] ?? null;

            if ($choice !== null && $choice->isClip()) {
                $hash = $scene->prompt->inputHash();
                $fallback = $this->assets->findReusable($hash, $video, $scene->sceneId) !== null ? CostMath::amount('0') : $this->estimateOrNull($scene->prompt);
                $plans[$scene->sceneId] = new ScenePlan($scene->prompt, $choice->inputHash, true, CostMath::amount('0'), (string) $choice->clip?->getKey(), true, $fallback);

                continue;
            }

            $hash = $scene->prompt->inputHash();
            $reused = $this->assets->findReusable($hash, $video, $scene->sceneId) !== null;
            $plans[$scene->sceneId] = new ScenePlan($scene->prompt, $hash, $reused, $reused ? CostMath::amount('0') : $this->estimateOrNull($scene->prompt), character: true);
        }

        $ordered = [];
        foreach ($script->sceneIds() as $sceneId) {
            if (isset($plans[$sceneId])) {
                $ordered[] = $plans[$sceneId];
            }
        }

        return $ordered;
    }

    /**
     * Creates the missing `visual` steps (one per planned scene, with its estimate; `failed` with the reason for an
     * image scene without prompt/query) and queues the pending ones. Running it again creates nothing new.
     *
     * @return int number of jobs queued
     *
     * @throws VisualScriptException when the video's Short is not in its revision (nothing is created)
     */
    public function start(Video $video): int
    {
        $script = VisualScript::for($video);
        $plans = $this->plan($video);

        DB::transaction(function () use ($video, $plans, $script): void {
            $existing = PipelineStep::query()
                ->where('video_id', $video->getKey())
                ->where('step', PipelineStepName::Visual)
                ->whereNotNull('scene_key')
                ->pluck('scene_key')
                ->all();

            foreach ($plans as $plan) {
                if (! in_array($plan->sceneId(), $existing, true)) {
                    $this->createStep($video, $plan->sceneId(), PipelineStepStatus::Pending, $plan->estimatedCostUsd);
                }
            }

            foreach (array_keys($script->emptyPrompts) as $sceneId) {
                if (! in_array($sceneId, $existing, true)) {
                    $this->createStep($video, $sceneId, PipelineStepStatus::Failed, null, $script->missingPromptReason($sceneId));
                }
            }
        });

        return $this->dispatch($video);
    }

    /**
     * Queues the video's `pending` visual steps that are not already queued, as one batch on queue `visual`
     * (failures allowed).
     *
     * @return int number of jobs queued
     */
    public function dispatch(Video $video): int
    {
        return $this->dispatchSteps($video, $this->steps($video, PipelineStepStatus::Pending));
    }

    /**
     * After a budget approval: paused visual steps back to `pending`, the video back to `producing`, and only the
     * steps moved here are dispatched (a step set `pending` elsewhere already has its job).
     *
     * @return int number of jobs queued
     */
    public function resume(Video $video): int
    {
        $moved = DB::transaction(function () use ($video): array {
            $moved = [];
            foreach ($this->steps($video, PipelineStepStatus::Paused) as $step) {
                $changed = PipelineStep::query()
                    ->whereKey($step->getKey())
                    ->where('status', PipelineStepStatus::Paused->value)
                    ->update(['status' => PipelineStepStatus::Pending->value, 'error' => null]);

                if ($changed === 1) {
                    $moved[] = $step;
                }
            }

            $video->refresh();
            if ($video->status === VideoStatus::PausedBudget) {
                $video->forceFill(['status' => VideoStatus::Producing])->save();
            }

            return $moved;
        });

        return $this->dispatchSteps($video, $moved);
    }

    /**
     * Estimate of generating the step's image again (no reuse); null without a usable price or prompt.
     */
    public function redoEstimate(PipelineStep $step): ?string
    {
        $prompt = $this->promptOf($step);

        return $prompt === null ? null : $this->estimateOrNull($prompt);
    }

    /**
     * «Refazer imagem»: generates the scene image again (never reused, also on a later retry or resume, until a new
     * image is stored); the video's old image asset of that scene is replaced (its file stays while another asset
     * uses it).
     *
     * @return bool whether a job was queued now; false when one is already queued for the step (it does the redo)
     *
     * @throws InvalidArgumentException when the step is not a finished scene visual step
     * @throws RenderInProgress while the video's render is under way (nothing changed, T14f H1)
     */
    public function redo(PipelineStep $step): bool
    {
        $this->assertSceneStep($step, PipelineStepStatus::Done);
        $this->render->assertIdle((string) $step->video_id);
        $stepId = (string) $step->getKey();

        SceneImageMarkers::markRedo($stepId);
        SceneImageMarkers::clearUnreadable($stepId);

        $step->forceFill([
            'status' => PipelineStepStatus::Pending,
            'error' => null,
            'finished_at' => null,
            'estimated_cost_usd' => $this->redoEstimate($step),
        ])->save();

        return $this->dispatchOne($step, true);
    }

    /**
     * «Tentar de novo» on a failed step, with a fresh estimate. Reuse is allowed (a step whose image was paid but
     * not recorded records it now) unless a redo is still pending for the step.
     *
     * @return bool whether a job was queued now; false when one is already queued for the step
     *
     * @throws InvalidArgumentException when the step is not a failed scene visual step
     * @throws RenderInProgress while the video's render is under way (nothing changed, T14f H1)
     */
    public function retry(PipelineStep $step): bool
    {
        $this->assertSceneStep($step, PipelineStepStatus::Failed);
        $this->render->assertIdle((string) $step->video_id);

        $step->forceFill([
            'status' => PipelineStepStatus::Pending,
            'error' => null,
            'finished_at' => null,
            'estimated_cost_usd' => $this->redoEstimate($step),
        ])->save();

        return $this->dispatchOne($step, false);
    }

    /**
     * Queues the video's `pending` character scene steps (decision 104) that are not queued, once every scene has its
     * audio (called when `VideoAudioCompleted` fires). First the finished steps are checked against the real slots
     * ({@see CharacterVisuals::reconcile()}): those whose clip no longer fits go back to `pending` and are queued
     * with the others. The character scenes are read from the payload, so a step whose character is no longer ready is
     * queued too (it ends with the narrator card).
     *
     * @return int number of jobs queued
     */
    public function dispatchCharacterScenes(Video $video): int
    {
        try {
            $ids = VisualScript::for($video)->payloadCharacterSceneIds();
        } catch (VisualScriptException) {
            return 0;
        }

        if ($ids === []) {
            return 0;
        }

        $this->characters->reconcile($video);

        $steps = array_values(array_filter(
            $this->steps($video, PipelineStepStatus::Pending),
            static fn (PipelineStep $step): bool => in_array((string) $step->scene_key, $ids, true),
        ));

        return $steps === [] ? 0 : $this->dispatchSteps($video, $steps);
    }

    /**
     * Ids of the video's `pending` character scene steps that wait for the audio of every scene (not queued on purpose:
     * they are not stuck). Decided from the step rows and the payload's character scenes, not from the character being
     * ready now (T18f M1).
     *
     * @return list<string>
     */
    public function stepsWaitingForAudio(Video $video): array
    {
        try {
            $ids = VisualScript::for($video)->payloadCharacterSceneIds();
        } catch (VisualScriptException) {
            return [];
        }

        if ($ids === []) {
            return [];
        }

        $pending = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Visual)
            ->where('status', PipelineStepStatus::Pending)
            ->whereIn('scene_key', $ids)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        return $pending === [] || $this->characters->audioReady($video) ? [] : array_values($pending);
    }

    /**
     * «Usar imagem» on a character scene (decision 104): the scene draws the image from the character's references
     * instead of its bank clip (reused when that image already exists), and keeps it on later runs.
     *
     * @return bool whether a job was queued now; false when one is already queued for the step (nothing changed)
     *
     * @throws InvalidArgumentException when the step is not a finished character scene step
     * @throws RenderInProgress while the video's render is under way (nothing changed)
     */
    public function useImage(PipelineStep $step): bool
    {
        $step->refresh();
        $video = Video::query()->find($step->video_id);
        $scene = null;

        if ($video !== null && $step->scene_key !== null && $step->step === PipelineStepName::Visual) {
            try {
                $scene = VisualScript::for($video)->characterScene((string) $step->scene_key);
            } catch (VisualScriptException) {
                $scene = null;
            }
        }

        if ($scene === null || ! in_array($step->status, [PipelineStepStatus::Done, PipelineStepStatus::Failed], true)) {
            throw new InvalidArgumentException(sprintf('Step %s is not a finished character scene step.', $step->getKey()));
        }

        $this->render->assertIdle((string) $step->video_id);
        $stepId = (string) $step->getKey();

        // A job is already queued for the step: it does what it was asked; write nothing (T18f L2).
        if (SceneImageMarkers::isQueued($stepId)) {
            return false;
        }

        SceneImageMarkers::markUseImage($stepId);
        SceneImageMarkers::clearUnreadable($stepId);

        $step->forceFill([
            'status' => PipelineStepStatus::Pending,
            'error' => null,
            'finished_at' => null,
            'estimated_cost_usd' => $this->estimateOrNull($scene->prompt),
        ])->save();

        return $this->dispatchOne($step, false);
    }

    /**
     * «Voltar à escolha automática» on a character scene (T18f L3): the manual choice is dropped and the scene chooses
     * again like the first time (a matching bank clip, else the image: see {@see automaticEstimate()}).
     *
     * @return bool whether a job was queued now; false when one is already queued for the step (nothing changed)
     *
     * @throws InvalidArgumentException when the step is not a finished character scene step
     * @throws RenderInProgress while the video's render is under way (nothing changed)
     */
    public function returnToAutomatic(PipelineStep $step): bool
    {
        if (SceneImageMarkers::isQueued((string) $step->getKey())) {
            return false;
        }

        $this->characters->automatic($step);

        return $this->dispatchOne($step, false);
    }

    /**
     * What {@see returnToAutomatic()} would cost: `0.0000` for a bank clip or an image that already exists, else the
     * image estimate; null without a usable price.
     */
    public function automaticEstimate(PipelineStep $step): ?string
    {
        return $this->characters->automaticEstimate($step);
    }

    /**
     * @param  list<PipelineStep>  $steps
     */
    private function dispatchSteps(Video $video, array $steps): int
    {
        $waiting = $this->stepsWaitingForAudio($video);
        $steps = array_values(array_filter($steps, static fn (PipelineStep $step): bool => ! in_array((string) $step->getKey(), $waiting, true)));
        $marked = array_values(array_filter($steps, static fn (PipelineStep $step): bool => SceneImageMarkers::markQueued((string) $step->getKey())));

        if ($marked === []) {
            return 0;
        }

        try {
            Bus::batch(array_map(static fn (PipelineStep $step): GenerateSceneImage => new GenerateSceneImage((string) $step->getKey()), $marked))
                ->name('Imagens do vídeo '.$video->getKey())
                ->allowFailures()
                ->onQueue(GenerateSceneImage::QUEUE)
                ->dispatch();
        } catch (Throwable $exception) {
            foreach ($marked as $step) {
                SceneImageMarkers::clearQueued((string) $step->getKey());
            }

            throw $exception;
        }

        return count($marked);
    }

    private function dispatchOne(PipelineStep $step, bool $force): bool
    {
        $stepId = (string) $step->getKey();

        // A character scene step waits for the audio of every scene on purpose (decision 104): nothing to queue now,
        // `VideoAudioCompleted` does it (T18f). The step is `pending`, so the action is not lost.
        $video = Video::query()->find($step->video_id);
        if ($video !== null && in_array($stepId, $this->stepsWaitingForAudio($video), true)) {
            return true;
        }

        if (! SceneImageMarkers::markQueued($stepId)) {
            return false;
        }

        try {
            GenerateSceneImage::dispatch($stepId, $force);
        } catch (Throwable $exception) {
            SceneImageMarkers::clearQueued($stepId);

            throw $exception;
        }

        return true;
    }

    private function createStep(Video $video, string $sceneId, PipelineStepStatus $status, ?string $estimate, ?string $error = null): void
    {
        PipelineStep::query()->create([
            'video_id' => $video->getKey(),
            'step' => PipelineStepName::Visual,
            'scene_key' => $sceneId,
            'status' => $status,
            'attempts' => 0,
            'estimated_cost_usd' => $estimate,
            'error' => $error,
            'finished_at' => $status === PipelineStepStatus::Failed ? now() : null,
        ]);
    }

    private function promptOf(PipelineStep $step): ?ImagePrompt
    {
        $video = Video::query()->find($step->video_id);

        if ($video === null || $step->scene_key === null) {
            return null;
        }

        try {
            $script = VisualScript::for($video);
        } catch (VisualScriptException) {
            return null;
        }

        return $script->prompt($step->scene_key) ?? $script->characterScene($step->scene_key)?->prompt;
    }

    private function estimateOrNull(ImagePrompt $prompt): ?string
    {
        try {
            return $this->generator->estimateFor($prompt);
        } catch (MissingPriceException|InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The video's scene visual steps with a status, in video order.
     *
     * @return list<PipelineStep>
     */
    private function steps(Video $video, PipelineStepStatus $status): array
    {
        try {
            $order = array_flip(VisualScript::for($video)->sceneIds());
        } catch (VisualScriptException) {
            $order = [];
        }

        /** @var Collection<int, PipelineStep> $steps */
        $steps = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Visual)
            ->where('status', $status)
            ->whereNotNull('scene_key')
            ->get();

        return $steps->sortBy(fn (PipelineStep $step): int => $order[(string) $step->scene_key] ?? PHP_INT_MAX)->values()->all();
    }

    private function assertSceneStep(PipelineStep $step, PipelineStepStatus $status): void
    {
        $step->refresh();

        if ($step->step !== PipelineStepName::Visual || $step->scene_key === null || $step->status !== $status) {
            throw new InvalidArgumentException(sprintf(
                'Only a scene visual step with status "%s" can do that (step %s is "%s").',
                $status->value,
                $step->getKey(),
                $step->status->value,
            ));
        }
    }
}
