<?php

declare(strict_types=1);

use App\Domain\Audio\PauseReason;
use App\Domain\Costs\VideoBudget;
use App\Domain\Visuals\SceneImageGenerator;
use App\Domain\Visuals\ScenePlan;
use App\Domain\Visuals\VisualErrorMessage;
use App\Domain\Visuals\VisualProduction;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoStatus;
use App\Jobs\Visuals\GenerateSceneImage;
use App\Models\Asset;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\ProviderPrice;
use App\Models\User;
use App\Models\Video;
use Illuminate\Bus\PendingBatch;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\VisualFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config()->set('services.gemini.key', 'AIza-test-visuals');
    $this->prices = VisualFakes::prices();
});

function visuals(): VisualProduction
{
    return app(VisualProduction::class);
}

/**
 * @return list<PipelineStep>
 */
function visualStepsOf(Video $video): array
{
    $order = array_flip(VisualFakes::IMAGE_SCENES);

    return PipelineStep::query()
        ->where('video_id', $video->getKey())
        ->where('step', PipelineStepName::Visual)
        ->get()
        ->sortBy(fn (PipelineStep $step): int => $order[$step->scene_key] ?? 99)
        ->values()
        ->all();
}

function visualStepOf(Video $video, string $sceneKey): PipelineStep
{
    return PipelineStep::query()
        ->where('video_id', $video->getKey())
        ->where('step', PipelineStepName::Visual)
        ->where('scene_key', $sceneKey)
        ->firstOrFail();
}

function imageAssetOf(Video $video, string $sceneKey): Asset
{
    return Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Visual)->where('scene_key', $sceneKey)->sole();
}

function runImageJob(PipelineStep $step, int $attempt = 1, bool $force = false): GenerateSceneImage
{
    $job = (new GenerateSceneImage((string) $step->getKey(), $force))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    $job->handle(app(SceneImageGenerator::class));

    return $job;
}

describe('plan and start', function (): void {
    it('plans one image per ai_image, ai_video and stock scene, with the estimate of one 1K image', function (): void {
        $plans = visuals()->plan(VisualFakes::video());

        expect(array_map(fn (ScenePlan $plan): string => $plan->sceneId(), $plans))->toBe(VisualFakes::IMAGE_SCENES)
            ->and(array_map(fn (ScenePlan $plan): string => $plan->prompt->sourceType, $plans))->toBe(['ai_image', 'ai_video', 'stock'])
            ->and(array_map(fn (ScenePlan $plan): ?string => $plan->estimatedCostUsd, $plans))->each->toBe(VisualFakes::ESTIMATE_1K)
            ->and(array_map(fn (ScenePlan $plan): bool => $plan->reused, $plans))->each->toBeFalse()
            ->and($plans[0]->inputHash)->toBe($plans[0]->prompt->inputHash());
    });

    it('creates the visual steps only for image scenes and queues them as a batch on queue visual', function (): void {
        Bus::fake();
        $video = VisualFakes::video();

        expect(visuals()->start($video))->toBe(3);

        $steps = visualStepsOf($video);
        expect(array_map(fn (PipelineStep $step): ?string => $step->scene_key, $steps))->toBe(VisualFakes::IMAGE_SCENES)
            ->and(array_map(fn (PipelineStep $step): PipelineStepStatus => $step->status, $steps))->each->toBe(PipelineStepStatus::Pending)
            ->and(array_map(fn (PipelineStep $step): ?string => $step->estimated_cost_usd, $steps))->each->toBe(VisualFakes::ESTIMATE_1K);

        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->count() === 3
            && $batch->queue() === 'visual'
            && $batch->allowsFailures()
            && $batch->jobs->pluck('stepId')->all() === array_map(fn (PipelineStep $step): string => $step->getKey(), $steps));
    });

    it('creates no new steps when started again', function (): void {
        Bus::fake();
        $video = VisualFakes::video();

        visuals()->start($video);
        visuals()->start($video);

        expect(PipelineStep::query()->where('video_id', $video->getKey())->count())->toBe(3);
    });

    it('plans no image for a video with only template and character scenes', function (): void {
        Bus::fake();
        // The example's Short sh01 has two template scenes; s003 (a `labeled_diagram`, which gets an illustration
        // since decision 89) becomes a `timeline`.
        $revision = VisualFakes::revision(visuals: ['s003' => ['type' => 'template', 'template' => 'timeline', 'params' => ['year' => '1853', 'label' => 'Brake']]]);
        $video = Video::factory()->producing()->short('sh01')->create(['script_revision_id' => $revision->getKey()]);

        expect(visuals()->plan($video))->toBe([])
            ->and(visuals()->start($video))->toBe(0);
        Bus::assertNothingBatched();
    });

    it('uses 9:16 and only the scenes of the Short', function (): void {
        VisualFakes::fakeApi();
        $video = VisualFakes::video(shortKey: 'sh01');

        visuals()->start($video);

        expect(array_map(fn (PipelineStep $step): ?string => $step->scene_key, visualStepsOf($video)))->toBe(['s003'])
            ->and(VisualFakes::requests())->toHaveCount(1)
            ->and(VisualFakes::requests()[0]['response_format']['aspect_ratio'])->toBe('9:16')
            ->and(imageAssetOf($video, 's003')->meta['aspect_ratio'])->toBe('9:16');
    });

    it('lists the missing key as a blocker', function (): void {
        expect(visuals()->blockers())->toBe([]);

        config()->set('services.gemini.key', '');

        expect(visuals()->blockers())->toBe(['GEMINI_API_KEY não está configurada no .env.']);
    });
});

describe('generation', function (): void {
    it('generates every image: files, assets, ledger and steps done', function (): void {
        VisualFakes::fakeApi();
        $video = VisualFakes::video();

        visuals()->start($video);

        $disk = Storage::disk('local');
        $steps = visualStepsOf($video);
        $asset = imageAssetOf($video, 's003');

        expect(array_map(fn (PipelineStep $step): PipelineStepStatus => $step->status, $steps))->each->toBe(PipelineStepStatus::Done)
            ->and($steps[0]->attempts)->toBe(1)
            ->and($steps[0]->finished_at)->not->toBeNull()
            ->and(VisualFakes::requests())->toHaveCount(3)
            ->and(VisualFakes::requests()[0]['input'])->toBe(VisualFakes::AI_IMAGE_PROMPT.'. Style: clean editorial illustration, soft light. no text, no letters, no logos, no watermark')
            ->and(VisualFakes::requests()[2]['input'])->toStartWith('Photograph: '.VisualFakes::STOCK_QUERY.'. Style: realistic documentary photograph.')
            ->and($asset->path)->toMatch('#^images/'.$asset->input_hash.'/[0-9a-z]{26}\.png$#')
            ->and($asset->disk)->toBe('local')
            ->and($asset->pipeline_step_id)->toBe($steps[0]->getKey())
            ->and($asset->checksum)->toBe(hash('sha256', (string) $disk->get($asset->path)))
            ->and($asset->meta)->toBeJsonEquivalentTo([
                'prompt' => VisualFakes::requests()[0]['input'],
                'model' => 'gemini-nano-banana-2.1',
                'aspect_ratio' => '16:9',
                'image_size' => '1K',
                'width' => 32,
                'height' => 18,
                'mime_type' => 'image/png',
                'source_type' => 'ai_image',
                'reused_from_asset_id' => null,
                'cost_ledger_ids' => CostLedger::query()->where('pipeline_step_id', $steps[0]->getKey())->pluck('id')->all(),
                'usage' => [
                    'input_tokens' => 100,
                    'image_output_tokens' => 1120,
                    'text_output_tokens' => 900,
                    'thought_tokens' => 900,
                    'estimated' => true,
                    'raw_shape' => [],
                ],
            ])
            ->and(imageAssetOf($video, 's004')->meta['source_type'])->toBe('ai_video')
            ->and(imageAssetOf($video, 's005')->meta['source_type'])->toBe('stock');

        // The fake answers have no usage: each image is recorded from the estimate, in three rows (decision 88).
        $ledger = CostLedger::query()->where('video_id', $video->getKey())->get();
        $firstStep = $ledger->where('pipeline_step_id', $steps[0]->getKey())->sortBy('cost_usd')->values();
        expect($ledger)->toHaveCount(9)
            ->and($ledger->pluck('provider')->unique()->all())->toBe(['google'])
            ->and($ledger->pluck('operation')->unique()->all())->toBe(['image'])
            ->and($ledger->pluck('unit_type')->unique()->all())->toBe(['tokens'])
            ->and($firstStep->pluck('units')->all())->toBe(['100.0000', '900.0000', '1120.0000'])
            ->and($firstStep->pluck('cost_usd')->all())->toBe(['0.0002', '0.0068', '0.0336'])
            ->and($firstStep->pluck('provider_price_id')->all())->toBe([
                $this->prices['input']->getKey(),
                $this->prices['output_text']->getKey(),
                $this->prices['output_image']->getKey(),
            ])
            ->and($ledger->pluck('pipeline_step_id')->unique()->sort()->values()->all())->toBe(collect($steps)->map->getKey()->sort()->values()->all());
    });

    it('reads the full steps response shape too', function (): void {
        VisualFakes::fakeApi(fn (): mixed => VisualFakes::stepsImage(VisualFakes::jpeg(32, 18)));
        $video = VisualFakes::video();

        visuals()->start($video);

        expect(imageAssetOf($video, 's003')->path)->toEndWith('.jpg')
            ->and(imageAssetOf($video, 's003')->meta['mime_type'])->toBe('image/jpeg')
            ->and(visualStepOf($video, 's003')->status)->toBe(PipelineStepStatus::Done);
    });

    it('reuses an image with the same input hash: no call, no cost, same file', function (): void {
        VisualFakes::fakeApi();
        $revision = VisualFakes::revision();
        $first = VisualFakes::video($revision);
        visuals()->start($first);

        $second = VisualFakes::video($revision);
        $plans = visuals()->plan($second);
        visuals()->start($second);

        $original = imageAssetOf($first, 's003');
        $reused = imageAssetOf($second, 's003');

        expect(array_map(fn (ScenePlan $plan): bool => $plan->reused, $plans))->each->toBeTrue()
            ->and(array_map(fn (ScenePlan $plan): ?string => $plan->estimatedCostUsd, $plans))->each->toBe('0.0000')
            ->and(VisualFakes::requests())->toHaveCount(3)
            ->and($reused->path)->toBe($original->path)
            ->and($reused->checksum)->toBe($original->checksum)
            ->and($reused->input_hash)->toBe($original->input_hash)
            ->and($reused->meta['reused_from_asset_id'])->toBe($original->getKey())
            ->and(visualStepOf($second, 's003')->status)->toBe(PipelineStepStatus::Done)
            ->and(visualStepOf($second, 's003')->estimated_cost_usd)->toBe('0.0000')
            ->and(CostLedger::query()->where('video_id', $second->getKey())->count())->toBe(0);

        // A third video reused from the reuse still points to the original asset.
        $third = VisualFakes::video($revision);
        visuals()->start($third);

        expect(imageAssetOf($third, 's003')->meta['reused_from_asset_id'])->toBe($original->getKey());
    });

    it('does not reuse when the file is gone from disk', function (): void {
        VisualFakes::fakeApi();
        $revision = VisualFakes::revision();
        $first = VisualFakes::video($revision);
        visuals()->start($first);
        Storage::disk('local')->delete(imageAssetOf($first, 's003')->path);

        $second = VisualFakes::video($revision);
        visuals()->start($second);

        expect(VisualFakes::requests())->toHaveCount(4)
            ->and(imageAssetOf($second, 's003')->meta['reused_from_asset_id'])->toBeNull()
            ->and(CostLedger::query()->where('video_id', $second->getKey())->count())->toBe(3);
    });

    it('fails the step without calling when there is no price', function (): void {
        Bus::fake();
        $video = VisualFakes::video();
        visuals()->start($video);
        foreach ($this->prices as $price) {
            $price->delete();
        }
        Http::fake();

        runImageJob(visualStepOf($video, 's003'));

        expect(visualStepOf($video, 's003')->status)->toBe(PipelineStepStatus::Failed)
            ->and(visualStepOf($video, 's003')->error)->toBe('Sem preço vigente google/gemini-nano-banana-2.1-output-image: cadastre-o em Preços e use «Tentar de novo».');
        Http::assertNothingSent();
    });
});

describe('retries and refusals', function (): void {
    it('releases on 429 respecting Retry-After, then records the cost once on success', function (): void {
        Bus::fake();
        $video = VisualFakes::video();
        visuals()->start($video);
        $step = visualStepOf($video, 's003');
        VisualFakes::fakeApi(fn (Request $request, int $number): mixed => $number === 1
            ? Http::response(['error' => ['code' => 429, 'message' => 'Quota', 'status' => 'RESOURCE_EXHAUSTED']], 429, ['Retry-After' => '7'])
            : VisualFakes::outputImage());

        runImageJob($step)->assertReleased(delay: 7);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Pending)
            ->and($step->error)->toStartWith('Tentativa 1 falhou; nova tentativa em 7 s. Detalhe: Gemini HTTP 429 (RESOURCE_EXHAUSTED)')
            ->and($step->attempts)->toBe(1)
            ->and(CostLedger::query()->count())->toBe(0);

        runImageJob($step, 2)->assertNotReleased();

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($step->attempts)->toBe(2)
            ->and($step->error)->toBeNull()
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(3)
            ->and(Asset::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(1);
    });

    it('uses the backoff when a retryable error has no Retry-After', function (int $attempt, int $delay): void {
        Bus::fake();
        $video = VisualFakes::video();
        visuals()->start($video);
        VisualFakes::fakeApi(fn (): mixed => Http::response([], 503));

        runImageJob(visualStepOf($video, 's003'), $attempt)->assertReleased(delay: $delay);
    })->with([[1, 10], [2, 30], [3, 60], [4, 120]]);

    it('fails the step after the last attempt, without a cost', function (): void {
        Bus::fake();
        $video = VisualFakes::video();
        visuals()->start($video);
        VisualFakes::fakeApi(fn (): mixed => Http::response(['error' => ['message' => 'boom', 'status' => 'INTERNAL']], 500));

        runImageJob(visualStepOf($video, 's003'), 5)->assertNotReleased();

        expect(visualStepOf($video, 's003')->status)->toBe(PipelineStepStatus::Failed)
            ->and(visualStepOf($video, 's003')->error)->toBe('A Gemini falhou ou não respondeu em 5 tentativa(s). Detalhe: Gemini HTTP 500 (INTERNAL): boom')
            ->and(CostLedger::query()->count())->toBe(0)
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing);
    });

    it('fails a refused prompt at once with the refusal text', function (): void {
        Bus::fake();
        $video = VisualFakes::video();
        visuals()->start($video);
        VisualFakes::fakeApi(fn (): mixed => VisualFakes::refusal('This request violates the policy.'));

        runImageJob(visualStepOf($video, 's004'))->assertNotReleased();

        $step = visualStepOf($video, 's004');
        expect($step->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toBe(VisualErrorMessage::BLOCKED_PREFIX.' «This request violates the policy.». Ajuste o prompt da cena no roteiro.')
            ->and($step->error)->not->toContain('AIza-test-visuals')
            ->and(Asset::query()->count())->toBe(0)
            ->and(CostLedger::query()->count())->toBe(0)
            ->and(VisualFakes::requests())->toHaveCount(1);
    });

    it('fails a non-retryable 400 at once, in pt_BR', function (): void {
        Bus::fake();
        $video = VisualFakes::video();
        visuals()->start($video);
        VisualFakes::fakeApi(fn (): mixed => Http::response(['error' => ['message' => 'Unsupported aspect ratio', 'status' => 'INVALID_ARGUMENT']], 400));

        runImageJob(visualStepOf($video, 's003'))->assertNotReleased();

        expect(visualStepOf($video, 's003')->error)
            ->toBe('A Gemini recusou o pedido desta cena. Detalhe: Gemini HTTP 400 (INVALID_ARGUMENT): Unsupported aspect ratio');
    });

    it('keeps the file of a paid call when the cost cannot be recorded, and records it on «Tentar de novo»', function (): void {
        Bus::fake();
        $video = VisualFakes::video();
        visuals()->start($video);
        $step = visualStepOf($video, 's003');
        // The price is removed while the (paid) call is in flight, so recording the cost fails afterwards.
        VisualFakes::fakeApi(function (): mixed {
            ProviderPrice::query()->each(fn (ProviderPrice $price): ?bool => $price->delete());

            return VisualFakes::outputImage();
        });

        runImageJob($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toStartWith('A imagem foi gerada e guardada, mas o custo não foi registrado. Sem preço vigente google/gemini-nano-banana-2.1-output-image')
            ->and(Asset::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(1)
            ->and(CostLedger::query()->count())->toBe(0);

        VisualFakes::price();
        Bus::fake();
        visuals()->retry($step);
        Bus::assertDispatched(GenerateSceneImage::class, fn (GenerateSceneImage $job): bool => $job->stepId === $step->getKey() && ! $job->force);
        runImageJob($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(3)
            ->and(VisualFakes::requests())->toHaveCount(1);
    });
});

describe('budget gate (decision 59)', function (): void {
    it('pauses the scenes over budget, then a new limit and resume generate them', function (): void {
        VisualFakes::fakeApi();
        $video = VisualFakes::video(VisualFakes::revision(['budget_long_usd' => '0.05']));

        visuals()->start($video);

        $steps = visualStepsOf($video);
        expect($video->refresh()->status)->toBe(VideoStatus::PausedBudget)
            ->and(collect($steps)->pluck('status')->unique()->all())->toBe([PipelineStepStatus::Paused])
            ->and(PauseReason::of($steps[0]->error))->toBe(PauseReason::Budget)
            ->and($steps[0]->error)->toContain('passa do limite (US$ 0,05, orçamento do canal)')
            ->and(VisualFakes::requests())->toBe([]);

        app(VideoBudget::class)->approve($video, '0.13', User::factory()->create(), $steps[0]);

        expect(visuals()->resume($video))->toBe(3)
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing)
            ->and(collect(visualStepsOf($video))->pluck('status')->unique()->all())->toBe([PipelineStepStatus::Done])
            ->and(CostLedger::query()->where('video_id', $video->getKey())->count())->toBe(9);
    });

    it('counts the step once: the estimate of the step being checked is not added twice', function (): void {
        Bus::fake();
        // Exactly the three images: 3 × 0.0406 = 0.1218.
        $video = VisualFakes::video(VisualFakes::revision(['budget_long_usd' => '0.13']));
        visuals()->start($video);
        VisualFakes::fakeApi();

        runImageJob(visualStepOf($video, 's003'));

        expect(visualStepOf($video, 's003')->status)->toBe(PipelineStepStatus::Done);
    });
});

describe('«Refazer imagem»', function (): void {
    it('generates the image again, replaces the asset and deletes the old file', function (): void {
        VisualFakes::fakeApi();
        $video = VisualFakes::video();
        visuals()->start($video);
        $old = imageAssetOf($video, 's003');
        $step = visualStepOf($video, 's003');

        expect(visuals()->redoEstimate($step))->toBe(VisualFakes::ESTIMATE_1K);

        visuals()->redo($step);

        $new = imageAssetOf($video, 's003');
        expect(VisualFakes::requests())->toHaveCount(4)
            ->and($new->getKey())->not->toBe($old->getKey())
            ->and($new->path)->not->toBe($old->path)
            ->and($new->input_hash)->toBe($old->input_hash)
            ->and(Asset::query()->whereKey($old->getKey())->exists())->toBeFalse()
            ->and(Storage::disk('local')->exists($old->path))->toBeFalse()
            ->and(Storage::disk('local')->exists($new->path))->toBeTrue()
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($step->attempts)->toBe(2)
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(6);
    });

    it('keeps the old file while another video still uses it', function (): void {
        VisualFakes::fakeApi();
        $revision = VisualFakes::revision();
        $first = VisualFakes::video($revision);
        visuals()->start($first);
        $second = VisualFakes::video($revision);
        visuals()->start($second);
        $shared = imageAssetOf($first, 's003')->path;

        visuals()->redo(visualStepOf($first, 's003'));

        expect(Storage::disk('local')->exists($shared))->toBeTrue()
            ->and(imageAssetOf($second, 's003')->path)->toBe($shared)
            ->and(imageAssetOf($first, 's003')->path)->not->toBe($shared);
    });

    it('only redoes finished steps and only retries failed ones', function (string $method, PipelineStepStatus $status): void {
        Bus::fake();
        $video = VisualFakes::video();
        visuals()->start($video);
        $step = visualStepOf($video, 's003');
        $step->forceFill(['status' => $status])->save();

        visuals()->{$method}($step);
    })->with([
        'redo pending' => ['redo', PipelineStepStatus::Pending],
        'retry done' => ['retry', PipelineStepStatus::Done],
    ])->throws(InvalidArgumentException::class, 'Only a scene visual step');
});
