<?php

declare(strict_types=1);

use App\Domain\Costs\VideoBudget;
use App\Domain\Visuals\Gemini\GeminiImageClient;
use App\Domain\Visuals\SceneImageGenerator;
use App\Domain\Visuals\SceneImageMarkers;
use App\Domain\Visuals\ScenePlan;
use App\Domain\Visuals\VisualProduction;
use App\Domain\Visuals\VisualScriptException;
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
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\VisualFakes;

/**
 * T12b: fixes from the T12 review (claim, paid unreadable answers, redo intent, cost per generation, empty prompts,
 * image checks, RetryInfo, refreshed estimates, model, channel-scoped reuse).
 */
beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config()->set('services.gemini.key', 'AIza-test-t12b');
    $this->price = VisualFakes::price();
});

function t12bVisuals(): VisualProduction
{
    return app(VisualProduction::class);
}

function t12bStep(Video $video, string $sceneKey): PipelineStep
{
    return PipelineStep::query()
        ->where('video_id', $video->getKey())
        ->where('step', PipelineStepName::Visual)
        ->where('scene_key', $sceneKey)
        ->firstOrFail();
}

function t12bAsset(Video $video, string $sceneKey): Asset
{
    return Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Visual)->where('scene_key', $sceneKey)->sole();
}

function t12bRun(PipelineStep $step, int $attempt = 1, bool $force = false): GenerateSceneImage
{
    $job = (new GenerateSceneImage((string) $step->getKey(), $force))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    $job->handle(app(SceneImageGenerator::class));

    return $job;
}

/**
 * A 200 whose image cannot be used (a GIF header, not PNG/JPEG).
 */
function t12bUnreadable(): mixed
{
    return Http::response(['output_image' => ['data' => base64_encode('GIF89a not really an image')]]);
}

/**
 * A producing video whose three image steps exist and are queued (Bus faked), ready for direct job runs.
 */
function t12bStartedVideo(?Video $video = null): Video
{
    Bus::fake();
    $video ??= VisualFakes::video();
    t12bVisuals()->start($video);

    return $video;
}

describe('H1 — one paid call per step', function (): void {
    it('derives the stale threshold from the queue retry_after', function (): void {
        expect(SceneImageGenerator::staleRunningSeconds())->toBe(270);

        config()->set('queue.connections.redis.retry_after', 400);

        expect(SceneImageGenerator::staleRunningSeconds())->toBe(430);

        config()->set('queue.default', 'redis');
        config()->set('queue.connections.redis.retry_after', 100);

        // Never below the job timeout.
        expect(SceneImageGenerator::staleRunningSeconds())->toBe(GenerateSceneImage::TIMEOUT_SECONDS + 30);
    });

    it('lets a second job of the same step wait while the first call is in flight, then exit: one call, one cost', function (): void {
        $this->freezeSecond();
        $video = t12bStartedVideo();
        $step = t12bStep($video, 's003');
        $second = null;
        VisualFakes::fakeApi(function (Request $request, int $number) use (&$second, $step): mixed {
            if ($number === 1) {
                $second = t12bRun($step);
            }

            return VisualFakes::outputImage(VisualFakes::pngFor($request));
        });

        t12bRun($step)->assertNotReleased();

        $second->assertReleased(delay: 271);
        expect(VisualFakes::requests())->toHaveCount(1)
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($step->attempts)->toBe(1)
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(3);

        // When it wakes up the step is done: it ends without calling.
        t12bRun($step, 2)->assertNotReleased();
        expect(VisualFakes::requests())->toHaveCount(1);
    });

    it('waits for a running step until it is stale, then takes it over', function (): void {
        $this->freezeSecond();
        $video = t12bStartedVideo();
        $step = t12bStep($video, 's003');
        VisualFakes::fakeApi();

        $step->forceFill(['status' => PipelineStepStatus::Running, 'started_at' => now()->subSeconds(100)])->save();
        t12bRun($step)->assertReleased(delay: 171);
        expect(VisualFakes::requests())->toBe([])
            ->and(SceneImageMarkers::isQueued((string) $step->getKey()))->toBeTrue();

        $step->forceFill(['started_at' => now()->subSeconds(271)])->save();
        t12bRun($step, 2)->assertNotReleased();

        expect(VisualFakes::requests())->toHaveCount(1)
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Done);
    });

    it('does nothing for a paused or failed step (only pending or stale running steps are claimed)', function (PipelineStepStatus $status): void {
        $video = t12bStartedVideo();
        $step = t12bStep($video, 's003');
        $step->forceFill(['status' => $status])->save();
        Http::fake();

        t12bRun($step)->assertNotReleased();

        expect($step->refresh()->status)->toBe($status);
        Http::assertNothingSent();
    })->with([[PipelineStepStatus::Paused], [PipelineStepStatus::Failed]]);

    it('is not ShouldBeUnique: the queued marker and the claim do that job', function (): void {
        expect(new GenerateSceneImage('x'))->not->toBeInstanceOf(ShouldBeUnique::class);
    });

    it('never queues a step that is already queued or waiting a retry', function (): void {
        $video = t12bStartedVideo();

        expect(t12bVisuals()->dispatch($video))->toBe(0);
        Bus::assertBatchCount(1);

        SceneImageMarkers::clearQueued((string) t12bStep($video, 's004')->getKey());

        expect(t12bVisuals()->dispatch($video))->toBe(1);
        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->pluck('stepId')->all() === [t12bStep($video, 's004')->getKey()]);
    });

    it('keeps the marker while a job waits a retry and removes it when the job ends', function (): void {
        $video = t12bStartedVideo();
        $step = t12bStep($video, 's003');
        $id = (string) $step->getKey();
        VisualFakes::fakeApi(fn (Request $request, int $number): mixed => $number === 1
            ? Http::response([], 503)
            : VisualFakes::outputImage(VisualFakes::pngFor($request)));

        t12bRun($step)->assertReleased(delay: 10);
        expect(SceneImageMarkers::isQueued($id))->toBeTrue()
            ->and(t12bVisuals()->dispatch($video))->toBe(0);

        t12bRun($step, 2);
        expect(SceneImageMarkers::isQueued($id))->toBeFalse();
    });

    it('removes the marker and fails the step when the queue fails the job', function (): void {
        $video = t12bStartedVideo();
        $step = t12bStep($video, 's003');

        (new GenerateSceneImage((string) $step->getKey()))->failed(new RuntimeException('Timed out'));

        expect(SceneImageMarkers::isQueued((string) $step->getKey()))->toBeFalse()
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toContain('Timed out');
    });

    it('resumes only the steps it moved from paused to pending', function (): void {
        $video = t12bStartedVideo();
        $video->forceFill(['status' => VideoStatus::PausedBudget])->save();
        foreach (['s003', 's004', 's005'] as $sceneKey) {
            SceneImageMarkers::clearQueued((string) t12bStep($video, $sceneKey)->getKey());
        }
        t12bStep($video, 's003')->forceFill(['status' => PipelineStepStatus::Paused])->save();
        t12bStep($video, 's005')->forceFill(['status' => PipelineStepStatus::Paused])->save();
        // s004 stays pending: another path owns it (e.g. a job waiting a retry).

        expect(t12bVisuals()->resume($video))->toBe(2)
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing);

        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->pluck('stepId')->all() === [
            t12bStep($video, 's003')->getKey(),
            t12bStep($video, 's005')->getKey(),
        ]);
    });

    it('says honestly when «Tentar de novo» or «Refazer imagem» found a job already queued', function (): void {
        $video = t12bStartedVideo();
        $failed = t12bStep($video, 's003');
        $done = t12bStep($video, 's004');
        $failed->forceFill(['status' => PipelineStepStatus::Failed])->save();
        $done->forceFill(['status' => PipelineStepStatus::Done])->save();
        Bus::fake();

        expect(t12bVisuals()->retry($failed))->toBeFalse()
            ->and(t12bVisuals()->redo($done))->toBeFalse()
            ->and($failed->refresh()->status)->toBe(PipelineStepStatus::Pending);
        Bus::assertNotDispatched(GenerateSceneImage::class);

        SceneImageMarkers::clearQueued((string) $failed->getKey());
        $failed->forceFill(['status' => PipelineStepStatus::Failed])->save();

        expect(t12bVisuals()->retry($failed))->toBeTrue();
        Bus::assertDispatched(GenerateSceneImage::class, fn (GenerateSceneImage $job): bool => $job->stepId === $failed->getKey());
    });
});

describe('M1 — paid but unreadable answers', function (): void {
    it('records an unreadable 200 as one image, retries once, and stores the next image with its own ledger rows', function (): void {
        $video = t12bStartedVideo();
        $step = t12bStep($video, 's003');
        VisualFakes::fakeApi(fn (Request $request, int $number): mixed => $number === 1
            ? t12bUnreadable()
            : VisualFakes::outputImage(VisualFakes::pngFor($request)));

        t12bRun($step)->assertReleased(delay: 10);

        // No usage in the unreadable answer: the estimate of one image, in three rows (decision 88).
        $first = CostLedger::query()->where('pipeline_step_id', $step->getKey())->get();
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Pending)
            ->and($step->error)->toStartWith('Tentativa 1 falhou; nova tentativa em 10 s. Detalhe: Gemini (invalid_response)')
            ->and($first)->toHaveCount(3)
            ->and(bcadd(bcadd($first[0]->cost_usd, $first[1]->cost_usd, 4), $first[2]->cost_usd, 4))->toBe(VisualFakes::ESTIMATE_1K)
            ->and(Asset::query()->count())->toBe(0);

        t12bRun($step, 2)->assertNotReleased();

        $ledger = CostLedger::query()->where('pipeline_step_id', $step->getKey())->get();
        $ownIds = t12bAsset($video, 's003')->meta['cost_ledger_ids'];
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($ledger)->toHaveCount(6)
            ->and($ownIds)->toHaveCount(3)
            ->and(array_intersect($ownIds, $first->pluck('id')->all()))->toBe([])
            ->and(array_diff($ownIds, $ledger->pluck('id')->all()))->toBe([]);
    });

    it('fails the step on the second unreadable answer, with both answers recorded', function (): void {
        $video = t12bStartedVideo();
        $step = t12bStep($video, 's003');
        VisualFakes::fakeApi(fn (): mixed => t12bUnreadable());

        t12bRun($step)->assertReleased();
        t12bRun($step, 2)->assertNotReleased();

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toStartWith('A Gemini respondeu, mas a imagem não pôde ser usada (2 tentativa(s));')
            ->and(VisualFakes::requests())->toHaveCount(2)
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(6)
            ->and(Asset::query()->count())->toBe(0);
    });

    it('treats an image in the wrong aspect ratio as unreadable (paid, retried)', function (): void {
        $video = t12bStartedVideo();
        $step = t12bStep($video, 's003');
        VisualFakes::fakeApi(fn (): mixed => VisualFakes::outputImage(VisualFakes::png(32, 32)));

        t12bRun($step)->assertReleased(delay: 10);

        expect($step->refresh()->error)->toContain('the image is 32×32 px, not 16:9')
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(3);
    });

    it('only logs when the cost of an unreadable answer cannot be recorded', function (): void {
        Log::spy();
        $video = t12bStartedVideo();
        $step = t12bStep($video, 's003');
        VisualFakes::fakeApi(function (): mixed {
            ProviderPrice::query()->each(fn (ProviderPrice $price): ?bool => $price->delete());

            return t12bUnreadable();
        });

        t12bRun($step)->assertReleased();

        expect(CostLedger::query()->count())->toBe(0);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'unusable Gemini answer')
            && $context['pipeline_step_id'] === $step->getKey());
    });

    it('records nothing for a refusal and logs the response shape', function (): void {
        Log::spy();
        $video = t12bStartedVideo();
        VisualFakes::fakeApi(fn (): mixed => VisualFakes::refusal('No.'));

        t12bRun(t12bStep($video, 's003'))->assertNotReleased();

        expect(CostLedger::query()->count())->toBe(0);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'without an image')
            && in_array('steps[model_output].content[text]', $context['response_shape'], true));
    });
});

describe('M2 — the redo intent survives', function (): void {
    it('generates again on «Tentar de novo» after a failed «Refazer imagem», instead of reusing the old image', function (): void {
        // Calls 1–3: the first images; 4: the redo is refused; 5: the retry.
        VisualFakes::fakeApi(fn (Request $request, int $number): mixed => $number === 4
            ? Http::response(['error' => ['message' => 'Bad', 'status' => 'INVALID_ARGUMENT']], 400)
            : VisualFakes::outputImage(VisualFakes::pngFor($request)));
        $video = VisualFakes::video();
        t12bVisuals()->start($video);
        $step = t12bStep($video, 's003');
        $old = t12bAsset($video, 's003');

        t12bVisuals()->redo($step);
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and(SceneImageMarkers::hasRedo((string) $step->getKey()))->toBeTrue();

        t12bVisuals()->retry($step);

        $new = t12bAsset($video, 's003');
        expect(VisualFakes::requests())->toHaveCount(5)
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($new->getKey())->not->toBe($old->getKey())
            ->and($new->path)->not->toBe($old->path)
            ->and(SceneImageMarkers::hasRedo((string) $step->getKey()))->toBeFalse()
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(6);
    });

    it('generates again after a redo paused by the budget, once approved and resumed', function (): void {
        VisualFakes::fakeApi();
        // The three images fit (3 × 0.0406 = 0.1218); a fourth does not.
        $video = VisualFakes::video(VisualFakes::revision(['budget_long_usd' => '0.13']));
        t12bVisuals()->start($video);
        $step = t12bStep($video, 's003');
        $old = t12bAsset($video, 's003');

        t12bVisuals()->redo($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Paused)
            ->and($video->refresh()->status)->toBe(VideoStatus::PausedBudget)
            ->and(VisualFakes::requests())->toHaveCount(3);

        app(VideoBudget::class)->approve($video, '0.17', User::factory()->create(), $step);
        t12bVisuals()->resume($video);

        expect(VisualFakes::requests())->toHaveCount(4)
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(t12bAsset($video, 's003')->path)->not->toBe($old->path);
    });
});

describe('M3 — cost per generation', function (): void {
    it('records the cost of a redo whose cost failed, although the step has ledger rows of its first generation', function (): void {
        // Calls 1–3: the first images. Call 4 (the redo): a price per second takes over while the call is in flight,
        // so the image cannot be recorded afterwards.
        VisualFakes::fakeApi(function (Request $request, int $number): mixed {
            if ($number === 4) {
                ProviderPrice::factory()->create([
                    'provider' => 'google', 'sku' => 'gemini-nano-banana-2.1-output-image', 'unit_type' => 'second',
                    'unit_price_usd' => '0.010000', 'valid_from' => now((string) config('app.display_timezone'))->toDateString(),
                ]);
            }

            return VisualFakes::outputImage(VisualFakes::pngFor($request));
        });
        $video = VisualFakes::video();
        t12bVisuals()->start($video);
        $step = t12bStep($video, 's003');
        $firstLedger = CostLedger::query()->where('pipeline_step_id', $step->getKey())->pluck('id')->all();

        t12bVisuals()->redo($step);

        $asset = t12bAsset($video, 's003');
        expect($firstLedger)->toHaveCount(3)
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toStartWith('A imagem foi gerada e guardada, mas o custo não foi registrado.')
            ->and($step->error)->toContain('devem ser por tokens')
            ->and($asset->meta['cost_ledger_ids'])->toBe([])
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(3);

        ProviderPrice::query()->where('unit_type', 'second')->get()->each(fn (ProviderPrice $price): ?bool => $price->delete());
        t12bVisuals()->retry($step);

        $ledger = CostLedger::query()->where('pipeline_step_id', $step->getKey())->get();
        $ownIds = $asset->refresh()->meta['cost_ledger_ids'];
        expect(VisualFakes::requests())->toHaveCount(4)
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($ledger)->toHaveCount(6)
            ->and($ownIds)->toHaveCount(3)
            ->and(array_intersect($ownIds, $firstLedger))->toBe([])
            ->and(array_diff($ownIds, $ledger->pluck('id')->all()))->toBe([]);
    });

    it('stores no ledger ids nor usage on a reused asset', function (): void {
        VisualFakes::fakeApi();
        $revision = VisualFakes::revision();
        t12bVisuals()->start(VisualFakes::video($revision));
        $second = VisualFakes::video($revision);
        t12bVisuals()->start($second);

        expect(t12bAsset($second, 's003')->meta['cost_ledger_ids'])->toBe([])
            ->and(t12bAsset($second, 's003')->meta['usage'])->toBeNull()
            ->and(t12bAsset($second, 's003')->meta)->not->toHaveKey('cost_ledger_id')
            ->and(t12bAsset($second, 's003')->meta['reused_from_asset_id'])->not->toBeNull();
    });
});

describe('M5 / L8 — empty prompts and unknown Shorts fail visibly', function (): void {
    it('creates a failed step for an image scene with an empty prompt or query, and generates the others', function (): void {
        VisualFakes::fakeApi();
        $video = VisualFakes::video(VisualFakes::revision(visuals: [
            's003' => ['type' => 'ai_image', 'prompt' => " \n "],
            's005' => ['type' => 'stock', 'query' => ''],
        ]));

        expect(t12bVisuals()->start($video))->toBe(1)
            ->and(t12bStep($video, 's003')->status)->toBe(PipelineStepStatus::Failed)
            ->and(t12bStep($video, 's003')->error)->toBe('A cena s003 (ai_image) está sem «visual.prompt» no roteiro: corrija o roteiro e importe uma nova revisão.')
            ->and(t12bStep($video, 's003')->finished_at)->not->toBeNull()
            ->and(t12bStep($video, 's003')->estimated_cost_usd)->toBeNull()
            ->and(t12bStep($video, 's005')->error)->toBe('A cena s005 (stock) está sem «visual.query» no roteiro: corrija o roteiro e importe uma nova revisão.')
            ->and(t12bStep($video, 's004')->status)->toBe(PipelineStepStatus::Done)
            ->and(VisualFakes::requests())->toHaveCount(1)
            ->and(array_map(fn (ScenePlan $plan): string => $plan->sceneId(), t12bVisuals()->plan($video)))->toBe(['s004']);

        t12bVisuals()->start($video);
        expect(PipelineStep::query()->where('video_id', $video->getKey())->count())->toBe(3);

        t12bVisuals()->retry(t12bStep($video, 's003'));
        expect(t12bStep($video, 's003')->status)->toBe(PipelineStepStatus::Failed)
            ->and(t12bStep($video, 's003')->error)->toContain('está sem «visual.prompt»')
            ->and(VisualFakes::requests())->toHaveCount(1);
    });

    it('refuses to plan or start a Short that is not in the revision', function (string $method): void {
        Bus::fake();
        $video = VisualFakes::video(shortKey: 'sh99');

        expect(fn () => t12bVisuals()->{$method}($video))
            ->toThrow(VisualScriptException::class, 'O Short «sh99» não existe em shorts[] da revisão deste vídeo');
        expect(PipelineStep::query()->count())->toBe(0);
    })->with(['plan', 'start']);

    it('fails a step of a Short that is not in the revision, with the reason', function (): void {
        Http::fake();
        $video = VisualFakes::video(shortKey: 'sh99');
        $step = PipelineStep::query()->create([
            'video_id' => $video->getKey(), 'step' => PipelineStepName::Visual, 'scene_key' => 's003',
            'status' => PipelineStepStatus::Pending, 'attempts' => 0,
        ]);

        t12bRun($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toContain('O Short «sh99» não existe');
        Http::assertNothingSent();
    });
});

describe('L4, L5, L6', function (): void {
    it('waits the RetryInfo delay of a 503 too', function (): void {
        $video = t12bStartedVideo();
        VisualFakes::fakeApi(fn (): mixed => Http::response(['error' => ['status' => 'UNAVAILABLE', 'details' => [
            ['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => '45s'],
        ]]], 503));

        t12bRun(t12bStep($video, 's003'))->assertReleased(delay: 45);
    });

    it('refreshes the estimate on «Tentar de novo»', function (): void {
        $video = t12bStartedVideo();
        $step = t12bStep($video, 's003');
        $step->forceFill(['status' => PipelineStepStatus::Failed])->save();
        SceneImageMarkers::clearQueued((string) $step->getKey());
        // valid_from is a São Paulo date (decision 58); the UTC date is a day ahead from 21:00 there.
        VisualFakes::prices(now((string) config('app.display_timezone'))->toDateString(), '60.000000');

        t12bVisuals()->retry($step);

        // 1120 × 60/1M + 900 × 7.5/1M + 100 × 1.5/1M = 0.0672 + 0.0068 + 0.0002.
        expect($step->refresh()->estimated_cost_usd)->toBe('0.0742');
    });

    it('sends the model of the prompt, not the client default', function (): void {
        VisualFakes::fakeApi();
        app()->instance(GeminiImageClient::class, new GeminiImageClient(app(HttpFactory::class)));
        config()->set('pipeline.visuals.model', 'gemini-custom-model');
        VisualFakes::prices(model: 'gemini-custom-model');

        t12bVisuals()->start(VisualFakes::video());

        expect(app(GeminiImageClient::class)->model)->toBe('gemini-nano-banana-2.1')
            ->and(collect(VisualFakes::requests())->map(fn (Request $request): mixed => $request['model'])->unique()->all())->toBe(['gemini-custom-model']);
    });
});

describe('decision 84 — reuse only within the channel', function (): void {
    it('generates again for another channel with the same prompts', function (): void {
        VisualFakes::fakeApi();
        $first = VisualFakes::video();
        t12bVisuals()->start($first);

        $other = VisualFakes::video(VisualFakes::revision());
        $plans = t12bVisuals()->plan($other);
        t12bVisuals()->start($other);

        expect(array_map(fn (ScenePlan $plan): bool => $plan->reused, $plans))->each->toBeFalse()
            ->and(VisualFakes::requests())->toHaveCount(6)
            ->and(t12bAsset($other, 's003')->input_hash)->not->toBe(t12bAsset($first, 's003')->input_hash)
            ->and(t12bAsset($other, 's003')->meta['prompt'])->toBe(t12bAsset($first, 's003')->meta['prompt'])
            ->and(t12bAsset($other, 's003')->meta['reused_from_asset_id'])->toBeNull()
            ->and(CostLedger::query()->where('video_id', $other->getKey())->count())->toBe(9);
    });
});
