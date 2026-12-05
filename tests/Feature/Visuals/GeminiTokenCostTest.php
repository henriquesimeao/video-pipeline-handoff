<?php

declare(strict_types=1);

use App\Domain\Visuals\Gemini\GeminiBlocked;
use App\Domain\Visuals\Gemini\GeminiException;
use App\Domain\Visuals\Gemini\GeminiImageClient;
use App\Domain\Visuals\Gemini\GeminiInvalidResponse;
use App\Domain\Visuals\Gemini\GeminiUsage;
use App\Domain\Visuals\ImageCost;
use App\Domain\Visuals\SceneImageAssets;
use App\Domain\Visuals\SceneImageGenerator;
use App\Domain\Visuals\SceneImageMarkers;
use App\Domain\Visuals\ScenePlan;
use App\Domain\Visuals\VisualProduction;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Jobs\Visuals\GenerateSceneImage;
use App\Models\Asset;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\ProviderPrice;
use App\Models\Video;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\VisualFakes;

/**
 * T12c: Gemini image cost from the real token usage of the response (decision 88).
 */
beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config()->set('services.gemini.key', 'AIza-test-t12c');
    $this->prices = VisualFakes::prices();
});

function t12cStep(Video $video, string $sceneKey): PipelineStep
{
    return PipelineStep::query()
        ->where('video_id', $video->getKey())
        ->where('step', PipelineStepName::Visual)
        ->where('scene_key', $sceneKey)
        ->firstOrFail();
}

function t12cAsset(Video $video, string $sceneKey): Asset
{
    return Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Visual)->where('scene_key', $sceneKey)->sole();
}

function t12cRun(PipelineStep $step, int $attempt = 1): GenerateSceneImage
{
    $job = (new GenerateSceneImage((string) $step->getKey()))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    $job->handle(app(SceneImageGenerator::class));

    return $job;
}

function t12cStartedVideo(): Video
{
    Bus::fake();
    $video = VisualFakes::video();
    app(VisualProduction::class)->start($video);

    return $video;
}

/**
 * The step's ledger rows as [sku, units, cost], sorted by sku.
 *
 * @return list<array{string, string, string}>
 */
function t12cRows(PipelineStep $step): array
{
    return CostLedger::query()
        ->where('pipeline_step_id', $step->getKey())
        ->with('providerPrice')
        ->get()
        ->map(fn (CostLedger $row): array => [$row->providerPrice->sku, $row->units, $row->cost_usd])
        ->sortBy(fn (array $row): string => $row[0])
        ->values()
        ->all();
}

function t12cClientFailure(Closure $call): GeminiException
{
    try {
        $call();
    } catch (GeminiException $exception) {
        return $exception;
    }

    throw new RuntimeException('No GeminiException was thrown.');
}

/**
 * Turns the scene's asset meta into the old shape: a single `cost_ledger_id`, no `cost_ledger_ids` nor `usage`.
 */
function t12cLegacy(Asset $asset, ?string $ledgerId): void
{
    $meta = $asset->meta;
    unset($meta['cost_ledger_ids'], $meta['usage']);
    $meta['cost_ledger_id'] = $ledgerId;
    $asset->forceFill(['meta' => $meta])->save();
}

describe('usage parsing', function (): void {
    it('reads the full shape with image and text modalities, thinking separate', function (): void {
        $usage = GeminiUsage::fromResponse([
            'total_input_tokens' => 34,
            'total_output_tokens' => 1300,
            'output_tokens_by_modality' => [['modality' => 'image', 'tokens' => 1120], ['modality' => 'text', 'tokens' => 180]],
            'total_thought_tokens' => 900,
            'total_cached_tokens' => 0,
            'total_tokens' => 2234,
        ], '1K', images: 1, hasText: true);

        expect($usage->toArray())->toBe([
            'input_tokens' => 34,
            'image_output_tokens' => 1120,
            'text_output_tokens' => 1080,
            'thought_tokens' => 900,
            'estimated' => false,
            'raw_shape' => [
                'total_input_tokens', 'total_output_tokens', 'output_tokens_by_modality', 'total_thought_tokens',
                'total_cached_tokens', 'total_tokens', 'output_tokens_by_modality[image]', 'output_tokens_by_modality[text]',
            ],
        ]);
    });

    it('takes total_output_tokens as the image when the response is only the image and usage has only totals', function (): void {
        $usage = GeminiUsage::fromResponse(['total_input_tokens' => 17, 'total_output_tokens' => 2005], '1K', images: 1, hasText: false);

        expect([$usage->inputTokens, $usage->imageOutputTokens, $usage->textOutputTokens, $usage->thoughtTokens, $usage->estimated])
            ->toBe([17, 2005, 0, 0, false]);
    });

    it('counts thinking once, whether it is separate from or inside total_output_tokens', function (array $usage): void {
        $parsed = GeminiUsage::fromResponse($usage, '1K', images: 1, hasText: false);

        expect([$parsed->imageOutputTokens, $parsed->textOutputTokens, $parsed->thoughtTokens, $parsed->estimated])->toBe([1120, 900, 900, false]);
    })->with([
        'separate (input + output + thought = total)' => [['total_input_tokens' => 34, 'total_output_tokens' => 1120, 'total_thought_tokens' => 900, 'total_tokens' => 2054]],
        'inside (input + output = total)' => [['total_input_tokens' => 34, 'total_output_tokens' => 2020, 'total_thought_tokens' => 900, 'total_tokens' => 2054]],
        'inside, proven by the modalities' => [['total_input_tokens' => 34, 'total_output_tokens' => 2020, 'total_thought_tokens' => 900, 'output_tokens_by_modality' => [['modality' => 'image', 'tokens' => 1120]]]],
        'separate, no total' => [['total_input_tokens' => 34, 'total_output_tokens' => 1120, 'total_thought_tokens' => 900]],
    ]);

    it('counts as text what total_output_tokens has beyond the modalities', function (): void {
        $usage = GeminiUsage::fromResponse([
            'total_input_tokens' => 34,
            'total_output_tokens' => 1500,
            'output_tokens_by_modality' => [['modality' => 'image', 'tokens' => 1120], ['modality' => 'text', 'tokens' => 100]],
        ], '1K', images: 1, hasText: true);

        expect([$usage->imageOutputTokens, $usage->textOutputTokens, $usage->estimated])->toBe([1120, 380, false]);
    });

    it('estimates the image tokens of the size when an image comes with text and usage has no image modality', function (): void {
        $usage = GeminiUsage::fromResponse(['total_input_tokens' => 34, 'total_output_tokens' => 1900], '2K', images: 1, hasText: true);

        expect([$usage->imageOutputTokens, $usage->textOutputTokens, $usage->estimated])->toBe([1680, 220, true]);
    });

    it('accepts token counts as digit strings and ignores unreadable entries', function (): void {
        $usage = GeminiUsage::fromResponse([
            'total_input_tokens' => '34',
            'total_output_tokens' => '1120',
            'output_tokens_by_modality' => [['modality' => 'IMAGE', 'tokens' => '1120'], ['modality' => 'text', 'tokens' => -5], 'junk'],
            'total_thought_tokens' => '900',
        ], '1K', images: 1, hasText: false);

        expect([$usage->inputTokens, $usage->imageOutputTokens, $usage->textOutputTokens, $usage->estimated])->toBe([34, 1120, 900, false]);
    });

    it('returns null without a usage object, and estimates input and thinking that usage leaves out', function (): void {
        expect(GeminiUsage::fromResponse(null, '1K', 1, false))->toBeNull()
            ->and(GeminiUsage::fromResponse([], '1K', 1, false))->toBeNull()
            ->and(GeminiUsage::fromResponse([1, 2], '1K', 1, false))->toBeNull();

        $partial = GeminiUsage::fromResponse(['total_cached_tokens' => 0], '1K', images: 1, hasText: false);

        expect([$partial->inputTokens, $partial->imageOutputTokens, $partial->textOutputTokens, $partial->estimated])->toBe([100, 1120, 900, true]);
    });

    it('estimates from the config', function (): void {
        config()->set('pipeline.visuals.image_tokens', ['1K' => 1000, '2K' => 1680, '4K' => 3780]);
        config()->set('pipeline.visuals.estimated_thought_tokens', 500);
        config()->set('pipeline.visuals.estimated_input_tokens', 50);

        expect(GeminiUsage::estimate('1K')->toArray())->toBe([
            'input_tokens' => 50, 'image_output_tokens' => 1000, 'text_output_tokens' => 500, 'thought_tokens' => 500,
            'estimated' => true, 'raw_shape' => [],
        ])->and(GeminiUsage::estimate('4K')->imageOutputTokens)->toBe(3780);
    });

    it('gives the image its parsed usage, or the estimate when the response has none', function (): void {
        VisualFakes::fakeApi(fn (Request $request, int $number): mixed => VisualFakes::outputImage(
            VisualFakes::png(),
            $number === 1 ? VisualFakes::usage(input: 34, image: 1120, thought: 900) : null,
        ));
        $client = app(GeminiImageClient::class);

        $withUsage = $client->generate('A red elevator', '16:9');
        $without = $client->generate('A red elevator', '16:9');

        expect($withUsage->usage->estimated)->toBeFalse()
            ->and($withUsage->usage->inputTokens)->toBe(34)
            ->and($withUsage->responseShape)->toContain('usage')
            ->and($without->usage->toArray())->toBe(GeminiUsage::estimate('1K')->toArray())
            ->and($without->responseShape)->not->toContain('usage');
    });

    it('exposes the usage of a refusal and of an unusable answer, and null without it', function (): void {
        $usage = ['total_input_tokens' => 30, 'total_output_tokens' => 12, 'total_thought_tokens' => 200];
        VisualFakes::fakeApi(fn (Request $request, int $number): mixed => match ($number) {
            1 => VisualFakes::refusal('No.', $usage),
            2 => VisualFakes::refusal('No.'),
            default => Http::response(['output_image' => ['data' => '***'], 'usage' => $usage]),
        });
        $client = app(GeminiImageClient::class);

        $refusal = t12cClientFailure(fn () => $client->generate('x', '16:9'));
        $bare = t12cClientFailure(fn () => $client->generate('x', '16:9'));
        $unusable = t12cClientFailure(fn () => $client->generate('x', '16:9'));

        expect($refusal)->toBeInstanceOf(GeminiBlocked::class)
            ->and([$refusal->usage?->imageOutputTokens, $refusal->usage?->textOutputTokens, $refusal->usage?->hasOutputTokens()])->toBe([0, 212, true])
            ->and($bare->usage)->toBeNull()
            ->and($unusable)->toBeInstanceOf(GeminiInvalidResponse::class)
            ->and($unusable->usage?->inputTokens)->toBe(30);
    });
});

describe('estimate (decision 88)', function (): void {
    it('estimates image + thinking + input at the token prices, with the breakdown', function (): void {
        $cost = app(ImageCost::class);
        $plan = app(VisualProduction::class)->plan(VisualFakes::video());

        expect(array_map(fn (ScenePlan $plan): ?string => $plan->estimatedCostUsd, $plan))->each->toBe('0.0406')
            ->and($cost->breakdown('gemini-nano-banana-2.1', GeminiUsage::estimate('1K')))->toBe([
                ['part' => 'output_image', 'sku' => 'gemini-nano-banana-2.1-output-image', 'tokens' => 1120, 'cost_usd' => '0.0336'],
                ['part' => 'output_text', 'sku' => 'gemini-nano-banana-2.1-output-text', 'tokens' => 900, 'cost_usd' => '0.0068'],
                ['part' => 'input', 'sku' => 'gemini-nano-banana-2.1-input', 'tokens' => 100, 'cost_usd' => '0.0002'],
            ]);
    });

    it('uses the image tokens of the configured size', function (): void {
        config()->set('pipeline.visuals.image_size', '2K');

        // 1680 × 30/1M + 900 × 7.5/1M + 100 × 1.5/1M = 0.0504 + 0.0068 + 0.0002.
        expect(app(VisualProduction::class)->plan(VisualFakes::video())[0]->estimatedCostUsd)->toBe('0.0574');
    });

    it('plans no estimate and fails the step before calling when one token price is missing', function (): void {
        $this->prices['input']->delete();
        Http::fake();

        $video = t12cStartedVideo();
        expect(app(VisualProduction::class)->plan($video)[0]->estimatedCostUsd)->toBeNull();

        t12cRun(t12cStep($video, 's003'));

        expect(t12cStep($video, 's003')->status)->toBe(PipelineStepStatus::Failed)
            ->and(t12cStep($video, 's003')->error)->toBe('Sem preço vigente google/gemini-nano-banana-2.1-input: cadastre-o em Preços e use «Tentar de novo».');
        Http::assertNothingSent();
    });

    it('refuses token prices that are not per tokens', function (): void {
        $this->prices['output_text']->delete();
        ProviderPrice::factory()->create([
            'provider' => 'google', 'sku' => 'gemini-nano-banana-2.1-output-text', 'unit_type' => 'image',
            'unit_price_usd' => '0.010000', 'valid_from' => '2026-12-01',
        ]);
        Http::fake();
        $video = t12cStartedVideo();

        t12cRun(t12cStep($video, 's003'));

        expect(t12cStep($video, 's003')->error)
            ->toBe('Os preços vigentes google/gemini-nano-banana-2.1 (-input, -output-text e -output-image) devem ser por tokens: cadastre-os com unidade «1M tokens».');
        Http::assertNothingSent();
    });
});

describe('ledger by tokens', function (): void {
    it('records three rows with the right skus and costs from the real usage', function (): void {
        $video = t12cStartedVideo();
        $step = t12cStep($video, 's003');
        VisualFakes::fakeApi(fn (): mixed => VisualFakes::outputImage(null, VisualFakes::usage(input: 34, image: 1120, thought: 900)));

        t12cRun($step);

        // 1120 × 30/1M = 0.0336; 900 × 7.5/1M = 0.00675 → 0.0068; 34 × 1.5/1M = 0.000051 → 0.0001 (each row half-up).
        $asset = t12cAsset($video, 's003');
        $ledger = CostLedger::query()->where('pipeline_step_id', $step->getKey())->get();
        expect(t12cRows($step))->toBe([
            ['gemini-nano-banana-2.1-input', '34.0000', '0.0001'],
            ['gemini-nano-banana-2.1-output-image', '1120.0000', '0.0336'],
            ['gemini-nano-banana-2.1-output-text', '900.0000', '0.0068'],
        ])
            ->and($ledger->pluck('operation')->unique()->all())->toBe(['image'])
            ->and($ledger->pluck('unit_type')->unique()->all())->toBe(['tokens'])
            ->and($ledger->pluck('provider')->unique()->all())->toBe(['google'])
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($asset->meta['cost_ledger_ids'])->toEqualCanonicalizing($ledger->pluck('id')->all())
            ->and($asset->meta)->not->toHaveKey('cost_ledger_id')
            ->and($asset->meta['usage'])->toEqual([
                'input_tokens' => 34,
                'image_output_tokens' => 1120,
                'text_output_tokens' => 900,
                'thought_tokens' => 900,
                'estimated' => false,
                'raw_shape' => [
                    'total_input_tokens', 'total_output_tokens', 'output_tokens_by_modality', 'total_thought_tokens',
                    'total_cached_tokens', 'total_tokens', 'output_tokens_by_modality[image]',
                ],
            ]);
    });

    it('skips parts with zero tokens', function (): void {
        $video = t12cStartedVideo();
        $step = t12cStep($video, 's003');
        VisualFakes::fakeApi(fn (): mixed => VisualFakes::outputImage(null, VisualFakes::usage(input: 34, image: 1120, thought: 0)));

        t12cRun($step);

        expect(t12cRows($step))->toBe([
            ['gemini-nano-banana-2.1-input', '34.0000', '0.0001'],
            ['gemini-nano-banana-2.1-output-image', '1120.0000', '0.0336'],
        ])->and(t12cAsset($video, 's003')->meta['cost_ledger_ids'])->toHaveCount(2);
    });

    it('rolls back every row when one part cannot be recorded after the call, and keeps the image', function (): void {
        $video = t12cStartedVideo();
        $step = t12cStep($video, 's003');
        VisualFakes::fakeApi(function (): mixed {
            $this->prices['input']->delete();

            return VisualFakes::outputImage(null, VisualFakes::usage());
        });

        t12cRun($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toStartWith('A imagem foi gerada e guardada, mas o custo não foi registrado. Sem preço vigente google/gemini-nano-banana-2.1-input')
            ->and(CostLedger::query()->count())->toBe(0)
            ->and(t12cAsset($video, 's003')->meta['cost_ledger_ids'])->toBe([])
            ->and(t12cAsset($video, 's003')->meta['usage']['input_tokens'])->toBe(34);

        // «Tentar de novo»: the stored usage is recorded, no new call.
        ProviderPrice::factory()->create([
            'provider' => 'google', 'sku' => 'gemini-nano-banana-2.1-input', 'unit_type' => '1M tokens',
            'unit_price_usd' => '1.500000', 'valid_from' => '2026-12-01',
        ]);
        SceneImageMarkers::clearQueued((string) $step->getKey());
        app(VisualProduction::class)->retry($step);
        t12cRun($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(VisualFakes::requests())->toHaveCount(1)
            ->and(array_column(t12cRows($step), 1))->toBe(['34.0000', '1120.0000', '900.0000']);
    });

    it('records the billed tokens of a refusal that reports them, and fails the step', function (): void {
        $video = t12cStartedVideo();
        $step = t12cStep($video, 's004');
        VisualFakes::fakeApi(fn (): mixed => VisualFakes::refusal('This request violates the policy.', [
            'total_input_tokens' => 30,
            'total_output_tokens' => 12,
            'output_tokens_by_modality' => [['modality' => 'text', 'tokens' => 12]],
            'total_thought_tokens' => 200,
            'total_tokens' => 242,
        ]));

        t12cRun($step)->assertNotReleased();

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and(t12cRows($step))->toBe([
                ['gemini-nano-banana-2.1-input', '30.0000', '0.0000'],
                ['gemini-nano-banana-2.1-output-text', '212.0000', '0.0016'],
            ])
            ->and(Asset::query()->count())->toBe(0);
    });

    it('records nothing for a refusal without usage or whose usage reports no output', function (?array $usage): void {
        $video = t12cStartedVideo();
        VisualFakes::fakeApi(fn (): mixed => VisualFakes::refusal('No.', $usage));

        t12cRun(t12cStep($video, 's004'));

        expect(CostLedger::query()->count())->toBe(0)
            ->and(t12cStep($video, 's004')->status)->toBe(PipelineStepStatus::Failed);
    })->with([
        'no usage' => [null],
        'input only' => [['total_input_tokens' => 30, 'total_output_tokens' => 0]],
    ]);

    it('records the usage of a paid unusable answer', function (): void {
        $video = t12cStartedVideo();
        $step = t12cStep($video, 's003');
        VisualFakes::fakeApi(fn (): mixed => Http::response([
            'output_image' => ['data' => base64_encode('GIF89a not really')],
            'usage' => VisualFakes::usage(input: 40, image: 1120, thought: 1500),
        ]));

        t12cRun($step)->assertReleased(delay: 10);

        expect(t12cRows($step))->toBe([
            ['gemini-nano-banana-2.1-input', '40.0000', '0.0001'],
            ['gemini-nano-banana-2.1-output-image', '1120.0000', '0.0336'],
            ['gemini-nano-banana-2.1-output-text', '1500.0000', '0.0113'],
        ]);
    });

    it('records the usage of an image in the wrong aspect ratio (paid, retried)', function (): void {
        $video = t12cStartedVideo();
        $step = t12cStep($video, 's003');
        VisualFakes::fakeApi(fn (): mixed => VisualFakes::outputImage(VisualFakes::png(32, 32), VisualFakes::usage(input: 34, image: 1120, thought: 0)));

        t12cRun($step)->assertReleased();

        expect(array_column(t12cRows($step), 1))->toBe(['34.0000', '1120.0000']);
    });
});

describe('assets created before decision 88', function (): void {
    it('recognises the old single cost_ledger_id: «Tentar de novo» records nothing again', function (): void {
        VisualFakes::fakeApi();
        Bus::fake();
        $video = VisualFakes::video();
        app(VisualProduction::class)->start($video);
        $step = t12cStep($video, 's003');
        t12cRun($step);
        $asset = t12cAsset($video, 's003');
        t12cLegacy($asset, CostLedger::query()->where('pipeline_step_id', $step->getKey())->value('id'));

        expect(SceneImageAssets::ledgerIds($asset->refresh()))->toHaveCount(1);

        $step->forceFill(['status' => PipelineStepStatus::Failed])->save();
        app(VisualProduction::class)->retry($step);
        t12cRun($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(VisualFakes::requests())->toHaveCount(1)
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(3);
    });

    it('records the estimate for an old asset whose cost was never recorded', function (): void {
        VisualFakes::fakeApi();
        Bus::fake();
        $video = VisualFakes::video();
        app(VisualProduction::class)->start($video);
        $step = t12cStep($video, 's003');
        t12cRun($step);
        $asset = t12cAsset($video, 's003');
        t12cLegacy($asset, null);
        $before = CostLedger::query()->where('pipeline_step_id', $step->getKey())->pluck('id')->all();

        $step->forceFill(['status' => PipelineStepStatus::Failed])->save();
        app(VisualProduction::class)->retry($step);
        t12cRun($step);

        $new = CostLedger::query()->where('pipeline_step_id', $step->getKey())->whereNotIn('id', $before)->get();
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(VisualFakes::requests())->toHaveCount(1)
            ->and($new)->toHaveCount(3)
            ->and($asset->refresh()->meta['cost_ledger_ids'])->toEqualCanonicalizing($new->pluck('id')->all())
            ->and($asset->meta)->not->toHaveKey('cost_ledger_id');
    });
});
