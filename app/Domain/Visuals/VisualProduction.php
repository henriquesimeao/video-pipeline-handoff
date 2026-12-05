<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Costs\CostMath;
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

/**
 * Scene images of a video (decisions 72, 76, 77): one `visual` step per scene whose `visual.type` is `ai_image`,
 * `ai_video` or `stock` (template and character scenes get no step), generated in parallel on queue `visual`.
 *
 * Steps are never deleted and recreated (assets and ledger rows point to them): redoing resets the status.
 */
final readonly class VisualProduction
{
    public function __construct(
        private GeminiImageClient $client,
        private SceneImageGenerator $generator,
        private SceneImageAssets $assets,
    ) {}

    /**
     * Why the images cannot be generated now (pt_BR); empty when they can.
     *
     * @return list<string>
     */
    public function blockers(): array
    {
        return $this->client->hasApiKey() ? [] : ['GEMINI_API_KEY não está configurada no .env.'];
    }

    /**
     * The video's scene images in video order, with reuse and estimate (decision 56: reused → estimate 0).
     *
     * @return list<ScenePlan>
     */
    public function plan(Video $video): array
    {
        $plans = [];

        foreach (VisualScript::for($video)->prompts as $prompt) {
            $hash = $prompt->inputHash();
            $reused = $this->assets->findReusable($hash, $video, $prompt->sceneId) !== null;

            $plans[] = new ScenePlan(
                prompt: $prompt,
                inputHash: $hash,
                reused: $reused,
                estimatedCostUsd: $reused ? CostMath::amount('0') : $this->estimateOrNull($prompt),
            );
        }

        return $plans;
    }

    /**
     * Creates the missing `visual` steps (one per planned scene, with its estimate) and queues the pending ones.
     * Running it again creates nothing new.
     *
     * @return int number of jobs queued
     */
    public function start(Video $video): int
    {
        $plans = $this->plan($video);

        DB::transaction(function () use ($video, $plans): void {
            $existing = PipelineStep::query()
                ->where('video_id', $video->getKey())
                ->where('step', PipelineStepName::Visual)
                ->whereNotNull('scene_key')
                ->pluck('scene_key')
                ->all();

            foreach ($plans as $plan) {
                if (in_array($plan->sceneId(), $existing, true)) {
                    continue;
                }

                PipelineStep::query()->create([
                    'video_id' => $video->getKey(),
                    'step' => PipelineStepName::Visual,
                    'scene_key' => $plan->sceneId(),
                    'status' => PipelineStepStatus::Pending,
                    'attempts' => 0,
                    'estimated_cost_usd' => $plan->estimatedCostUsd,
                ]);
            }
        });

        return $this->dispatch($video);
    }

    /**
     * Queues the video's `pending` visual steps as one batch on queue `visual` (failures allowed).
     *
     * @return int number of jobs queued
     */
    public function dispatch(Video $video): int
    {
        $steps = $this->steps($video, PipelineStepStatus::Pending);

        if ($steps === []) {
            return 0;
        }

        Bus::batch(array_map(static fn (PipelineStep $step): GenerateSceneImage => new GenerateSceneImage((string) $step->getKey()), $steps))
            ->name('Imagens do vídeo '.$video->getKey())
            ->allowFailures()
            ->onQueue(GenerateSceneImage::QUEUE)
            ->dispatch();

        return count($steps);
    }

    /**
     * After a budget approval: paused visual steps back to `pending`, the video back to `producing`, and dispatch.
     *
     * @return int number of jobs queued
     */
    public function resume(Video $video): int
    {
        DB::transaction(function () use ($video): void {
            foreach ($this->steps($video, PipelineStepStatus::Paused) as $step) {
                $step->forceFill(['status' => PipelineStepStatus::Pending, 'error' => null])->save();
            }

            $video->refresh();
            if ($video->status === VideoStatus::PausedBudget) {
                $video->forceFill(['status' => VideoStatus::Producing])->save();
            }
        });

        return $this->dispatch($video);
    }

    /**
     * Estimate of generating the step's image again (no reuse); null without a usable price or prompt.
     */
    public function redoEstimate(PipelineStep $step): ?string
    {
        $video = Video::query()->find($step->video_id);
        $prompt = $video === null || $step->scene_key === null ? null : VisualScript::for($video)->prompt($step->scene_key);

        return $prompt === null ? null : $this->estimateOrNull($prompt);
    }

    /**
     * «Refazer imagem»: generates the scene image again (never reused); the video's old image asset of that scene is
     * replaced (its file stays while another asset uses it).
     *
     * @throws InvalidArgumentException when the step is not a finished scene visual step
     */
    public function redo(PipelineStep $step): void
    {
        $this->assertSceneStep($step, PipelineStepStatus::Done);

        $step->forceFill([
            'status' => PipelineStepStatus::Pending,
            'error' => null,
            'finished_at' => null,
            'estimated_cost_usd' => $this->redoEstimate($step),
        ])->save();

        GenerateSceneImage::dispatch((string) $step->getKey(), true);
    }

    /**
     * «Tentar de novo» on a failed step (reuse allowed: a step whose image was paid but not recorded records it now).
     *
     * @throws InvalidArgumentException when the step is not a failed scene visual step
     */
    public function retry(PipelineStep $step): void
    {
        $this->assertSceneStep($step, PipelineStepStatus::Failed);

        $step->forceFill(['status' => PipelineStepStatus::Pending, 'error' => null, 'finished_at' => null])->save();

        GenerateSceneImage::dispatch((string) $step->getKey());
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
        $order = array_flip(VisualScript::for($video)->sceneIds());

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
