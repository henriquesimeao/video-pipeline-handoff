<?php

declare(strict_types=1);

use App\Domain\Production\VideoProduction;
use App\Domain\Render\HyperFramesTemplates;
use App\Domain\Render\RemotionRenderer;
use App\Domain\Render\RemotionRenderRequest;
use App\Domain\Render\RenderAssets;
use App\Domain\Render\RenderBlocked;
use App\Domain\Render\RendererHealth;
use App\Domain\Render\RendererHealthCheck;
use App\Domain\Render\RenderProduction;
use App\Domain\Render\RenderSteps;
use App\Domain\Render\SceneCompositionWriter;
use App\Domain\Render\ScenePlanException;
use App\Domain\Render\ScenePlanner;
use App\Domain\Render\SceneRenderRunner;
use App\Domain\Render\VideoAssemblyRunner;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\Renderer;
use App\Enums\VideoStatus;
use App\Filament\Resources\Videos\Pages\ViewVideo;
use App\Filament\Resources\Videos\Support\RenderFigures;
use App\Http\Controllers\AssetMediaController;
use App\Jobs\Render\AssembleVideo;
use App\Jobs\Render\RenderScene;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\User;
use App\Models\Video;
use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\AudioFakes;
use Tests\Support\RenderFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    RenderFakes::configure();
    RenderFakes::fakeService();
    Bus::fake();
});

function t16(): RenderProduction
{
    return app(RenderProduction::class);
}

function t16RunScene(PipelineStep $step): RenderScene
{
    $job = (new RenderScene((string) $step->getKey()))->withFakeQueueInteractions();
    $job->handle(app(SceneRenderRunner::class), t16());

    return $job;
}

function t16RunAssembly(PipelineStep $step, string $name): AssembleVideo
{
    $job = (new AssembleVideo((string) $step->getKey(), $name))->withFakeQueueInteractions();
    $job->handle(app(VideoAssemblyRunner::class));

    return $job;
}

/**
 * Service where every scene render and every assembly is done at once (files written on the faked disk), with the
 * service times: a scene runs 12.5 s, an assembly 24 s.
 */
function t16FakeDone(): void
{
    RenderFakes::fakeService(
        renders: function (Request $request): mixed {
            $body = $request->method() === 'POST' ? $request->data() : null;
            $output = is_array($body) ? (string) $body['output'] : null;
            if ($output !== null) {
                Storage::disk('local')->put($output, 'MP4-'.$body['id']);
            }

            return Http::response(RenderFakes::status($body['id'] ?? basename($request->url()), 'done', [
                'output' => $output, 'duration_ms' => 1000, 'size_bytes' => 9,
                'started_at' => '2026-12-06T10:00:00.000Z', 'finished_at' => '2026-12-06T10:00:12.500Z',
            ]), $output === null ? 200 : 202);
        },
        assemblies: function (Request $request): mixed {
            $output = $request->method() === 'POST' ? (string) $request['output'] : null;
            if ($output !== null) {
                Storage::disk('local')->put($output, 'FINAL-'.$request['id']);
            }

            return Http::response(RenderFakes::status($request->method() === 'POST' ? (string) $request['id'] : basename($request->url()), 'done', [
                'output' => $output, 'duration_ms' => 6_700, 'size_bytes' => 7_022_500, 'frames' => 201,
                'loudness' => ['integrated' => -14.0, 'true_peak' => -1.5, 'lra' => 3.3],
                'started_at' => '2026-12-06T10:05:00.000Z', 'finished_at' => '2026-12-06T10:05:24.000Z',
            ]), 202);
        },
    );
}

/**
 * Runs every scene step of the render, then its assembly (output `<name>.mp4`).
 */
function t16Render(Video $video, PipelineStepName $name, string $output): void
{
    foreach (t16()->renderSteps($video, $name) as $step) {
        if ($step->scene_key !== null) {
            t16RunScene($step);
        }
    }

    t16RunAssembly(RenderSteps::assemblyStep($video, $name) ?? throw new RuntimeException('No assembly step.'), $output);
}

/**
 * A HyperFrames video rendered and assembled (status `review`, an up-to-date final).
 */
function t16Official(?Video $video = null): Video
{
    $video ??= RenderFakes::readyVideo();
    t16FakeDone();
    t16()->start($video);
    t16Render($video, PipelineStepName::Render, 'officialfinal01');

    return $video->refresh();
}

/**
 * The official video plus its comparison with the other engine, done.
 */
function t16Compared(?Video $video = null, string $output = 'comparison01'): Video
{
    $video = t16Official($video);
    t16()->startComparison($video);
    t16Render($video, PipelineStepName::RenderCompare, $output);

    return $video->refresh();
}

/**
 * @return list<Request>
 */
function t16Posts(string $path): array
{
    return array_values(array_filter(RenderFakes::requests($path), fn (Request $request): bool => $request->method() === 'POST'));
}

describe('Remotion adapter (T16a contract)', function (): void {
    it('sends the scene as a Remotion render: engine, template, frames, variables and only media in the folder', function (): void {
        $video = RenderFakes::readyVideo();
        $video->forceFill(['renderer' => Renderer::Remotion])->save();
        t16()->start($video);

        foreach (['s002', 's005'] as $sceneKey) {
            t16RunScene(PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Render)->where('scene_key', $sceneKey)->sole());
        }

        [$timeline, $stock] = t16Posts('/renders');
        $body = json_decode($timeline->body(), true);
        $planned = app(ScenePlanner::class)->planScene($video, 's002');

        expect(array_keys($body))->toEqualCanonicalizing(['id', 'engine', 'template', 'composition_dir', 'output', 'fps', 'frames', 'video_bitrate', 'variables'])
            ->and($body['engine'])->toBe('remotion')
            ->and($body['template'])->toBe('timeline')
            ->and($body['frames'])->toBe(30)
            ->and($body['fps'])->toBe(30)
            ->and($body['variables']['duration_s'])->toEqual(1)
            ->and($body['variables']['year'])->toBe($planned?->variables['year'])
            ->and($body['video_bitrate'])->toBe('20M')
            ->and($body['composition_dir'])->toBe("renders/{$video->getKey()}/scenes/s002/{$planned?->inputHash}/composition")
            ->and($body['output'])->toBe("renders/{$video->getKey()}/scenes/s002/{$planned?->inputHash}/scene.mp4")
            ->and($planned?->engine)->toBe(Renderer::Remotion)
            // Only media/… in the folder: none for the timeline (no logo), the photo for the stock scene.
            ->and(is_dir(Storage::disk('local')->path($body['composition_dir'].'/media')))->toBeTrue()
            ->and(RenderFakes::filesUnder($body['composition_dir']))->toBe([])
            ->and(RenderFakes::filesUnder((string) $stock['composition_dir']))->toBe(['media/image.jpg'])
            ->and($stock['template'])->toBe('image_motion')
            ->and(json_decode($stock->body(), true)['variables']['image'])->toBe('media/image.jpg');
    });

    it('writes the same media copies as HyperFrames, and the logo', function (): void {
        Storage::disk('local')->put('channels/logo.png', 'PNG-logo');
        $video = RenderFakes::readyVideo(channel: ['style' => ['logo' => 'channels/logo.png']]);
        $remotion = app(ScenePlanner::class)->planScene($video, 's005', null, Renderer::Remotion);
        $hyperframes = app(ScenePlanner::class)->planScene($video, 's005');

        $composition = app(SceneCompositionWriter::class)->write((string) $video->getKey(), $remotion ?? throw new RuntimeException, 'scene-x');

        expect(RenderFakes::filesUnder($composition->compositionDir))->toBe(['media/image.jpg', 'media/logo.png'])
            ->and($composition->template)->toBe('image_motion')
            ->and($composition->frames)->toBe($remotion->frames())
            ->and($remotion->media)->toBe($hyperframes?->media)
            ->and($remotion->variables)->toBe($hyperframes?->variables)
            ->and(Storage::disk('local')->get($composition->compositionDir.'/media/logo.png'))->toBe('PNG-logo');
    });

    it('validates the Remotion body before sending', function (string $template, int $frames): void {
        new RemotionRenderRequest('scene-x', $template, 'renders/v/c', 'renders/v/scene.mp4', 30, $frames);
    })->throws(InvalidArgumentException::class)->with([
        'unknown template' => ['bar_chart', 30],
        'no frame' => ['timeline', 0],
    ]);

    it('implements exactly the four scene compositions of T16a', function (): void {
        expect(RemotionRenderer::TEMPLATES)->toBe(['image_motion', 'timeline', 'labeled_diagram', 'narrator_card', 'character_clip']);
    });

    it('refuses a template key Remotion does not implement, which HyperFrames may have', function (): void {
        $templates = RenderFakes::templates();
        File::copyDirectory("{$templates}/timeline", "{$templates}/quote_card");
        $video = RenderFakes::readyVideo(payload: function (array $payload): array {
            $payload['scenes'][1]['visual'] = ['type' => 'template', 'template' => 'quote_card', 'params' => ['quote' => 'Safety first']];

            return $payload;
        });

        expect(app(ScenePlanner::class)->planScene($video, 's002')?->template)->toBe('quote_card')
            ->and(fn () => app(ScenePlanner::class)->plan($video, null, Renderer::Remotion))
            ->toThrow(ScenePlanException::class, 'Template sem implementação no Remotion: quote_card');
        RenderFakes::removeTemplates($templates);
    });

    it('reads the Remotion version from /health', function (): void {
        expect(RendererHealth::fromApi(['ok' => true, 'hyperframes' => '0.10.15', 'remotion' => '4.0.400'])->remotion)->toBe('4.0.400')
            ->and(RendererHealth::fromApi(['ok' => true, 'hyperframes' => '0.10.15'])->remotion)->toBeNull()
            ->and(app(RendererHealthCheck::class)->engineVersion(Renderer::Remotion))->toBe(RenderFakes::REMOTION_BUILD)
            ->and(app(RendererHealthCheck::class)->engineVersion(Renderer::HyperFrames))->toBe(RenderFakes::HYPERFRAMES);
    });
});

describe('engine in the input hash', function (): void {
    it('gives every scene a different hash per engine, so a render is never reused across engines', function (): void {
        $video = t16Official();
        $hyperframes = app(ScenePlanner::class)->hashes($video);
        $remotion = app(ScenePlanner::class)->hashes($video, null, Renderer::Remotion);

        expect(array_keys($remotion))->toBe(array_keys($hyperframes))
            ->and(array_intersect($remotion, $hyperframes))->toBe([])
            ->and(t16()->plan($video)->reusedCount())->toBe(6)
            ->and(t16()->plan($video, Renderer::Remotion)->reusedCount())->toBe(0);
    });

    it('uses the Remotion version instead of the template folder', function (): void {
        $templates = RenderFakes::templates();
        $video = RenderFakes::readyVideo();
        $base = app(ScenePlanner::class)->hashes($video, null, Renderer::Remotion);

        File::append("{$templates}/_shared/scene.css", "\n/* new */");
        app()->forgetInstance(HyperFramesTemplates::class);

        expect(app(ScenePlanner::class)->hashes($video, null, Renderer::Remotion))->toBe($base)
            ->and(app(ScenePlanner::class)->hashes($video, '4.0.401', Renderer::Remotion))->not->toBe($base)
            ->and(array_intersect(app(ScenePlanner::class)->hashes($video, '4.0.401', Renderer::Remotion), $base))->toBe([]);
        RenderFakes::removeTemplates($templates);
    });

    it('cannot plan Remotion without its version (retryable)', function (): void {
        RenderFakes::fakeService(remotion: null);

        try {
            app(ScenePlanner::class)->plan(RenderFakes::readyVideo(), null, Renderer::Remotion);
            $this->fail('No exception.');
        } catch (ScenePlanException $exception) {
            expect($exception->retryable)->toBeTrue()
                ->and($exception->getMessage())->toContain('não informou a versão do Remotion');
        }
    });
});

describe('«Renderizar» for a Remotion video', function (): void {
    it('renders and assembles with Remotion, the final says so', function (): void {
        $video = RenderFakes::readyVideo();
        $video->forceFill(['renderer' => Renderer::Remotion])->save();

        expect(t16()->blockers($video))->toBe([]);

        $video = t16Official($video);
        $final = app(RenderAssets::class)->final($video);

        expect(collect(t16Posts('/renders'))->pluck('engine')->unique()->all())->toBe(['remotion'])
            ->and($final?->meta)->toMatchArray(['kind' => 'final', 'engine' => 'remotion', 'engine_version' => RenderFakes::REMOTION_LABEL, 'engine_build' => RenderFakes::REMOTION_BUILD, 'hyperframes' => null])
            ->and(app(RenderAssets::class)->scene($video, 's001')?->meta['engine'])->toBe('remotion')
            ->and($video->status)->toBe(VideoStatus::Review)
            ->and(t16()->finalIsStale($video))->toBeFalse();
    });

    it('is blocked when the renderer has no Remotion, and HyperFrames videos are not', function (): void {
        RenderFakes::fakeService(remotion: null);
        $video = RenderFakes::readyVideo();
        $video->forceFill(['renderer' => Renderer::Remotion])->save();

        expect(t16()->blockers($video))->toBe(['O renderer não tem o Remotion (imagem anterior à T16a?): reconstrua e suba o serviço com «docker compose up -d --build renderer».'])
            ->and(t16()->blockers(RenderFakes::readyVideo()))->toBe([])
            ->and(fn () => t16()->start($video))->toThrow(RenderBlocked::class, 'não tem o Remotion');
    });
});

describe('comparison («Renderizar também com…»)', function (): void {
    it('needs an up-to-date official final and the other engine', function (): void {
        $video = RenderFakes::readyVideo();

        expect(t16()->comparisonBlockers($video))->toBe(['Renderize o vídeo com o HyperFrames antes de comparar.'])
            ->and(fn () => t16()->startComparison($video))->toThrow(RenderBlocked::class, 'antes de comparar');

        $video = t16Official($video);
        expect(t16()->comparisonBlockers($video))->toBe([]);

        $image = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Visual)->where('scene_key', 's005')->sole();
        $image->forceFill(['checksum' => hash('sha256', 'other')])->save();
        expect(t16()->comparisonBlockers($video))->toBe([RenderProduction::STALE_COMPARISON_BLOCKER]);

        $image->forceFill(['checksum' => hash('sha256', (string) Storage::disk('local')->get($image->path))])->save();
        RenderFakes::fakeService(remotion: null);
        Cache::forget(RenderProduction::HEALTH_CACHE_KEY);
        expect(t16()->comparisonBlockers($video))->toBe(['O renderer não tem o Remotion (imagem anterior à T16a?): reconstrua e suba o serviço com «docker compose up -d --build renderer».']);
    });

    it('creates render_compare steps and queues their scenes, without touching the video status', function (): void {
        $video = t16Official();
        Bus::fake();

        $queued = t16()->startComparison($video);

        $steps = t16()->renderSteps($video, PipelineStepName::RenderCompare);
        expect($queued)->toBe(6)
            ->and(array_map(fn (PipelineStep $step): ?string => $step->scene_key, $steps))->toBe(['s001', 's002', 's003', 's004', 's005', 's006', null])
            ->and(collect($steps)->pluck('status')->unique()->all())->toBe([PipelineStepStatus::Pending])
            ->and(t16()->renderSteps($video, PipelineStepName::Render))->toHaveCount(7)
            ->and(collect(t16()->renderSteps($video, PipelineStepName::Render))->pluck('status')->unique()->all())->toBe([PipelineStepStatus::Done])
            ->and($video->refresh()->status)->toBe(VideoStatus::Review)
            ->and(t16()->isInProgress($video))->toBeTrue()
            ->and(t16()->blockers($video))->toBe(['O render deste vídeo está em andamento: aguarde terminar.']);
        Bus::assertDispatchedTimes(RenderScene::class, 6);
    });

    it('renders with the other engine and keeps the official final, scenes and status', function (): void {
        $video = t16Official();
        $official = app(RenderAssets::class)->final($video);
        $officialScenes = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Render)->whereNotNull('scene_key')->pluck('id')->all();
        $before = count(t16Posts('/renders'));

        t16()->startComparison($video);
        t16Render($video, PipelineStepName::RenderCompare, 'comparison01');
        $video->refresh();

        $compare = array_slice(t16Posts('/renders'), $before);
        $comparison = app(RenderAssets::class)->comparison($video);
        $assembly = t16Posts('/assemblies')[1];

        expect(collect($compare)->pluck('engine')->all())->toBe(array_fill(0, 6, 'remotion'))
            ->and(app(RenderAssets::class)->final($video)?->getKey())->toBe($official?->getKey())
            ->and(Asset::query()->whereIn('id', $officialScenes)->count())->toBe(6)
            ->and(app(RenderAssets::class)->scene($video, 's003', Renderer::Remotion)?->meta['engine'])->toBe('remotion')
            ->and(app(RenderAssets::class)->scene($video, 's003')?->meta['engine'])->toBe('hyperframes')
            ->and($assembly['id'])->toBe("compare-{$video->getKey()}-1")
            ->and($assembly['scenes'][2]['path'])->toBe(app(RenderAssets::class)->scene($video, 's003', Renderer::Remotion)?->path)
            ->and($comparison?->meta)->toMatchArray(['kind' => 'comparison', 'engine' => 'remotion', 'engine_version' => RenderFakes::REMOTION_LABEL, 'frames' => 201])
            ->and($comparison?->meta['scene_hashes'])->toBe(app(ScenePlanner::class)->hashes($video, null, Renderer::Remotion))
            ->and($video->status)->toBe(VideoStatus::Review)
            ->and(t16()->finalIsStale($video))->toBeFalse()
            ->and($comparison !== null && RenderAssets::isComparison($comparison))->toBeTrue();
    });

    it('queues the comparison assembly once, after its own scenes only', function (): void {
        $video = t16Official();
        Bus::fake();
        t16()->startComparison($video);
        t16FakeDone();

        $scenes = RenderSteps::sceneSteps($video, PipelineStepName::RenderCompare);
        foreach (array_slice($scenes, 0, 5) as $step) {
            t16RunScene($step);
        }
        Bus::assertNotDispatched(AssembleVideo::class);

        t16RunScene($scenes[5]);
        expect(t16()->completeIfReady($video, PipelineStepName::RenderCompare))->toBeFalse()
            // The official assembly is done: nothing to queue for it.
            ->and(t16()->completeIfReady($video))->toBeFalse();

        Bus::assertDispatchedTimes(AssembleVideo::class, 1);
        Bus::assertDispatched(AssembleVideo::class, fn (AssembleVideo $job): bool => $job->stepId === (string) RenderSteps::assemblyStep($video, PipelineStepName::RenderCompare)?->getKey());
    });

    it('replaces the previous comparison, removing its file, and reuses the scenes it rendered', function (): void {
        $video = t16Compared();
        $first = app(RenderAssets::class)->comparison($video);
        $renders = count(t16Posts('/renders'));

        t16()->startComparison($video);
        t16Render($video, PipelineStepName::RenderCompare, 'comparison02');

        $second = app(RenderAssets::class)->comparison($video);
        expect($second?->getKey())->not->toBe($first?->getKey())
            ->and($second?->path)->toEndWith('/comparison02.mp4')
            ->and(Asset::query()->whereKey($first?->getKey())->exists())->toBeFalse()
            ->and(Storage::disk('local')->exists((string) $first?->path))->toBeFalse()
            ->and(count(t16Posts('/renders')))->toBe($renders)
            ->and(app(RenderAssets::class)->final($video)?->path)->toEndWith('/officialfinal01.mp4');
    });

    it('stores the timing facts of the scenes and of the assembly', function (): void {
        $video = t16Official();
        t16()->startComparison($video);
        foreach (RenderSteps::sceneSteps($video, PipelineStepName::RenderCompare) as $step) {
            t16RunScene($step);
        }

        // The scenes rendered from 10:00:00 to 10:03:20 (one after the other).
        $start = CarbonImmutable::parse('2026-12-06 10:00:00');
        $scenes = RenderSteps::sceneSteps($video, PipelineStepName::RenderCompare);
        foreach ($scenes as $index => $step) {
            $step->forceFill(['started_at' => $start->addSeconds(40 * $index), 'finished_at' => $start->addSeconds(40 * $index + 30)])->save();
        }
        $scenes[5]->forceFill(['finished_at' => $start->addSeconds(200)])->save();

        t16RunAssembly(RenderSteps::assemblyStep($video, PipelineStepName::RenderCompare) ?? throw new RuntimeException, 'comparison01');

        $comparison = app(RenderAssets::class)->comparison($video);
        expect(app(RenderAssets::class)->scene($video, 's001', Renderer::Remotion)?->meta['render_seconds'])->toEqual(12.5)
            ->and($comparison?->meta['render_seconds'])->toEqual(200)
            ->and($comparison?->meta['assembly_seconds'])->toEqual(24)
            ->and(app(RenderAssets::class)->final($video)?->meta['assembly_seconds'])->toEqual(24)
            ->and(app(RenderAssets::class)->final($video)?->meta['render_seconds'])->toBeNumeric();
    });

    it('fails a comparison scene without touching the official render', function (): void {
        $video = t16Official();
        t16()->startComparison($video);
        RenderFakes::fakeService(renders: fn (Request $request): mixed => Http::response(RenderFakes::status((string) ($request['id'] ?? 'x'), 'failed', [
            'error' => 'remotion crashed', 'error_code' => 'invalid_media',
        ]), 202));

        $step = RenderSteps::sceneSteps($video, PipelineStepName::RenderCompare)[0];
        t16RunScene($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toContain('remotion crashed')
            ->and($video->refresh()->status)->toBe(VideoStatus::Review)
            ->and(app(RenderAssets::class)->comparison($video))->toBeNull()
            ->and(app(RenderAssets::class)->final($video))->not->toBeNull();
    });
});

describe('«Tornar oficial»', function (): void {
    it('switches the renderer and swaps the two finals, and the new final is up to date', function (): void {
        $video = t16Compared();
        $official = app(RenderAssets::class)->final($video);
        $comparison = app(RenderAssets::class)->comparison($video);

        expect(t16()->makeOfficial($video))->toBe(Renderer::Remotion);
        $video->refresh();

        expect($video->renderer)->toBe(Renderer::Remotion)
            ->and(app(RenderAssets::class)->final($video)?->getKey())->toBe($comparison?->getKey())
            ->and(app(RenderAssets::class)->comparison($video)?->getKey())->toBe($official?->getKey())
            ->and(app(RenderAssets::class)->final($video)?->meta['kind'])->toBe('final')
            ->and(app(RenderAssets::class)->comparison($video)?->meta['engine'])->toBe('hyperframes')
            ->and($video->status)->toBe(VideoStatus::Review)
            ->and(t16()->finalIsStale($video))->toBeFalse()
            ->and(RenderProduction::comparisonEngine($video))->toBe(Renderer::HyperFrames);

        // «Renderizar de novo» now renders with Remotion: every scene is the video's own, nothing is sent.
        $renders = count(t16Posts('/renders'));
        Bus::fake();
        t16()->start($video);
        foreach (RenderSteps::sceneSteps($video) as $step) {
            t16RunScene($step);
        }
        expect(count(t16Posts('/renders')))->toBe($renders)
            ->and(collect(RenderSteps::sceneSteps($video))->pluck('status')->unique()->all())->toBe([PipelineStepStatus::Done]);
    });

    it('is refused without a comparison, while a render runs, or for an approved video', function (): void {
        $video = t16Official();
        expect(fn () => t16()->makeOfficial($video))->toThrow(RenderBlocked::class, 'Não há vídeo de comparação para tornar oficial.');

        $video = t16Compared(RenderFakes::readyVideo());
        Bus::fake();
        t16()->startComparison($video);
        expect(t16()->officialBlockers($video))->toBe([RenderProduction::UNFINISHED_RENDER_BLOCKER]);

        foreach (t16()->renderSteps($video, PipelineStepName::RenderCompare) as $step) {
            (new UniqueLock(app(Repository::class)))->release(new RenderScene((string) $step->getKey()));
            $step->forceFill(['status' => PipelineStepStatus::Done])->save();
        }
        $video->forceFill(['status' => VideoStatus::Approved])->save();

        expect(fn () => t16()->makeOfficial($video))->toThrow(RenderBlocked::class, 'Vídeo já aprovado: o renderizador oficial não pode mais mudar.')
            ->and($video->refresh()->renderer)->toBe(Renderer::HyperFrames);
    });
});

describe('stuck comparison steps («Retomar»)', function (): void {
    it('finds comparison scene steps whose job is gone and queues them again', function (): void {
        $video = t16Official();
        Bus::fake();
        t16()->startComparison($video);
        $step = RenderSteps::sceneSteps($video, PipelineStepName::RenderCompare)[1];
        (new UniqueLock(app(Repository::class)))->release(new RenderScene((string) $step->getKey()));

        expect(array_map(fn (PipelineStep $s): string => (string) $s->getKey(), app(VideoProduction::class)->stuckSteps($video)))->toBe([(string) $step->getKey()])
            ->and(app(VideoProduction::class)->requeueStuck($video))->toBe(1);
        Bus::assertDispatchedTimes(RenderScene::class, 7);
    });

    it('queues the comparison assembly when its scenes are done but its job is gone', function (): void {
        $video = t16Official();
        Bus::fake();
        t16()->startComparison($video);
        PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::RenderCompare)->whereNotNull('scene_key')
            ->update(['status' => PipelineStepStatus::Done->value]);

        expect(array_map(fn (PipelineStep $s): string => $s->step->value.':'.($s->scene_key ?? '-'), t16()->stuckSteps($video)))->toBe(['render_compare:-']);

        app(VideoProduction::class)->requeueStuck($video);

        Bus::assertDispatchedTimes(AssembleVideo::class, 1);
    });
});

describe('panel', function (): void {
    beforeEach(function (): void {
        config()->set('services.elevenlabs.key', 'sk_test_t16b_render_panel');
        AudioFakes::fakeApi();
        $this->actingAs(User::factory()->create());
    });

    it('offers «Renderizar também com Remotion» once the official final exists, with the plan of the other engine', function (): void {
        $video = RenderFakes::readyVideo();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertActionHasLabel('renderCompare', 'Renderizar também com Remotion')
            ->assertActionDisabled('renderCompare')
            ->assertActionHidden('makeOfficial');

        $video = t16Official($video);
        Bus::fake();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertActionEnabled('renderCompare')
            ->mountAction('renderCompare')
            ->assertMountedActionModalSee('6 no total')
            ->assertMountedActionModalSee('Reaproveitadas (sem render)')
            ->assertMountedActionModalSee('O vídeo oficial (HyperFrames), o status e o upload não mudam.')
            ->callMountedAction()
            ->assertNotified('Comparação na fila');

        expect(t16()->renderSteps($video, PipelineStepName::RenderCompare))->toHaveCount(7)
            ->and($video->refresh()->status)->toBe(VideoStatus::Review);
        Bus::assertDispatchedTimes(RenderScene::class, 6);
    });

    it('shows both players, the figures, the sample instants and the sync button', function (): void {
        $video = t16Compared();
        $official = app(RenderAssets::class)->final($video);
        $comparison = app(RenderAssets::class)->comparison($video);

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertSee('Comparação de renderizadores')
            ->assertSee(AssetMediaController::url($official ?? new Asset), false)
            ->assertSee(AssetMediaController::url($comparison ?? new Asset), false)
            ->assertSee('x-ref="official"', false)
            ->assertSee('x-ref="comparison"', false)
            ->assertSee('Oficial — HyperFrames '.RenderFakes::HYPERFRAMES)
            ->assertSee('Comparação — Remotion '.RenderFakes::REMOTION)
            ->assertSee('Quadros de amostra')
            ->assertSee('x-on:click="seek(0.670)"', false)
            ->assertSee('x-on:click="seek(2.345)"', false)
            ->assertSee('x-on:click="seek(4.020)"', false)
            ->assertSee('x-on:click="seek(5.695)"', false)
            ->assertSee('Sincronizar')
            ->assertSee('Tempo da montagem')
            ->assertSee('0 min 24 s')
            ->assertSee('8,4 Mbit/s')
            ->assertSee('I -14,0 LUFS · TP -1,5 dBTP · LRA 3,3 LU')
            ->assertDontSee((string) $comparison?->path)
            ->assertActionVisible('makeOfficial')
            ->assertActionEnabled('makeOfficial');
    });

    it('hides the comparison section without a comparison', function (): void {
        Livewire::test(ViewVideo::class, ['record' => t16Official()->getKey()])
            ->assertDontSee('Comparação de renderizadores')
            ->assertDontSee('Quadros de amostra');
    });

    it('makes the comparison official from the page', function (): void {
        $video = t16Compared();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->callAction('makeOfficial')
            ->assertNotified('Renderizador oficial: Remotion');

        expect($video->refresh()->renderer)->toBe(Renderer::Remotion)
            ->and(app(RenderAssets::class)->final($video)?->meta['engine'])->toBe('remotion');
    });

    it('computes the sample instants at 10, 35, 60 and 85 % of the duration', function (): void {
        expect(RenderFigures::sampleInstants(['duration_ms' => 60_000], []))->toBe([10 => 6.0, 35 => 21.0, 60 => 36.0, 85 => 51.0])
            ->and(RenderFigures::sampleInstants([], ['duration_ms' => 1_000]))->toBe([10 => 0.1, 35 => 0.35, 60 => 0.6, 85 => 0.85]);
    });

    it('serves the comparison final as video/mp4 with Range, only to a signed-in user', function (): void {
        $comparison = app(RenderAssets::class)->comparison(t16Compared());

        $this->get(AssetMediaController::url($comparison ?? new Asset), ['Range' => 'bytes=0-3'])
            ->assertStatus(206)
            ->assertHeader('Content-Type', 'video/mp4');

        auth()->logout();
        $this->get(AssetMediaController::url($comparison ?? new Asset))->assertRedirect();
    });
});
