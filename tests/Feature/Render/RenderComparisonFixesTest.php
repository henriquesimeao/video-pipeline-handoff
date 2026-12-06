<?php

declare(strict_types=1);

use App\Domain\Audio\AudioProduction;
use App\Domain\Music\MusicProduction;
use App\Domain\Production\VideoProduction;
use App\Domain\Render\RenderAssets;
use App\Domain\Render\RenderBlocked;
use App\Domain\Render\RendererHealth;
use App\Domain\Render\RendererHealthCheck;
use App\Domain\Render\RenderInProgress;
use App\Domain\Render\RenderProduction;
use App\Domain\Render\RenderSteps;
use App\Domain\Render\ScenePlanException;
use App\Domain\Render\ScenePlanner;
use App\Domain\Render\SceneRenderRunner;
use App\Domain\Render\VideoAssemblyRunner;
use App\Domain\Visuals\VisualProduction;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\Renderer;
use App\Enums\VideoStatus;
use App\Filament\Resources\Videos\Pages\ViewVideo;
use App\Filament\Resources\Videos\Support\RenderFigures;
use App\Jobs\Render\AssembleVideo;
use App\Jobs\Render\RenderScene;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\User;
use App\Models\Video;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\AudioFakes;
use Tests\Support\RenderFakes;
use Tests\Support\VisualFakes;

/*
 * T16c: review fixes of T16b — engine pinned per run (M1), the Remotion bundle in the hash (M2), comparable timings
 * (M3), availability per engine (L1), stale comparison (L2), engine per step on the page (L3), «Tornar oficial» to
 * review (L4), `wire:ignore` (L5).
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    RenderFakes::configure();
    RenderFakes::fakeService();
    Bus::fake();
});

function t16c(): RenderProduction
{
    return app(RenderProduction::class);
}

function t16cRunScene(PipelineStep $step): RenderScene
{
    $job = (new RenderScene((string) $step->getKey()))->withFakeQueueInteractions();
    $job->handle(app(SceneRenderRunner::class), t16c());

    return $job;
}

function t16cRunAssembly(PipelineStep $step, string $name): AssembleVideo
{
    $job = (new AssembleVideo((string) $step->getKey(), $name))->withFakeQueueInteractions();
    $job->handle(app(VideoAssemblyRunner::class));

    return $job;
}

/**
 * Every scene render and assembly is done at once (files on the faked disk). Service times: a scene 12.5 s, an
 * assembly 24 s; `$times` false leaves them out (the service did not send them). `/health` answers the given Remotion
 * version and bundle.
 */
function t16cFakeDone(bool $times = true, ?string $remotion = RenderFakes::REMOTION, ?string $remotionBundle = RenderFakes::REMOTION_BUNDLE): void
{
    RenderFakes::fakeService(
        renders: function (Request $request) use ($times): mixed {
            $body = $request->method() === 'POST' ? $request->data() : null;
            $output = is_array($body) ? (string) $body['output'] : null;
            if ($output !== null) {
                Storage::disk('local')->put($output, 'MP4-'.$body['id']);
            }

            return Http::response(RenderFakes::status($body['id'] ?? basename($request->url()), 'done', [
                'output' => $output, 'duration_ms' => 1000, 'size_bytes' => 9,
                ...($times ? ['started_at' => '2026-12-06T10:00:00.000Z', 'finished_at' => '2026-12-06T10:00:12.500Z'] : []),
            ]), $output === null ? 200 : 202);
        },
        assemblies: function (Request $request) use ($times): mixed {
            $output = $request->method() === 'POST' ? (string) $request['output'] : null;
            if ($output !== null) {
                Storage::disk('local')->put($output, 'FINAL-'.$request['id']);
            }

            return Http::response(RenderFakes::status($request->method() === 'POST' ? (string) $request['id'] : basename($request->url()), 'done', [
                'output' => $output, 'duration_ms' => 6_700, 'size_bytes' => 7_022_500, 'frames' => 201,
                'loudness' => ['integrated' => -14.0, 'true_peak' => -1.5, 'lra' => 3.3],
                ...($times ? ['started_at' => '2026-12-06T10:05:00.000Z', 'finished_at' => '2026-12-06T10:05:24.000Z'] : []),
            ]), 202);
        },
        remotion: $remotion,
        remotionBundle: $remotionBundle,
    );
}

function t16cRender(Video $video, PipelineStepName $name, string $output): void
{
    foreach (t16c()->renderSteps($video, $name) as $step) {
        if ($step->scene_key !== null) {
            t16cRunScene($step);
        }
    }

    t16cRunAssembly(RenderSteps::assemblyStep($video, $name) ?? throw new RuntimeException('No assembly step.'), $output);
}

function t16cOfficial(?Video $video = null): Video
{
    $video ??= RenderFakes::readyVideo();
    t16cFakeDone();
    t16c()->start($video);
    t16cRender($video, PipelineStepName::Render, 'officialfinal01');

    return $video->refresh();
}

function t16cCompared(?Video $video = null, string $output = 'comparison01'): Video
{
    $video = t16cOfficial($video);
    t16c()->startComparison($video);
    t16cRender($video, PipelineStepName::RenderCompare, $output);

    return $video->refresh();
}

function t16cRemotionVideo(): Video
{
    $video = RenderFakes::readyVideo();
    $video->forceFill(['renderer' => Renderer::Remotion])->save();

    return $video->refresh();
}

/**
 * @return list<Request>
 */
function t16cPosts(string $path): array
{
    return array_values(array_filter(RenderFakes::requests($path), fn (Request $request): bool => $request->method() === 'POST'));
}

function t16cForgetHealth(): void
{
    Cache::forget(RendererHealthCheck::CACHE_KEY);
}

describe('golden HyperFrames scene hash (unchanged since main)', function (): void {
    it('keeps the T14f input hash of every HyperFrames scene', function (): void {
        $video = RenderFakes::readyVideo(
            durations: [1_200, 1_500, 900, 1_100, 2_000, 700],
            channel: ['id' => '019af3c2-7b1c-7d2e-8f3a-00000000c0de', 'name' => 'Golden Channel', 'style' => []],
        );
        foreach (Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Visual)->get() as $image) {
            $image->forceFill(['checksum' => hash('sha256', 'golden-'.$image->scene_key)])->save();
        }

        // Computed on `main` before T16b with the same fixture (T16c review: the HyperFrames hash must not change).
        expect(app(ScenePlanner::class)->hashes($video, '0.10.15', Renderer::HyperFrames))->toBe([
            's001' => '6ce0b6bf2dd60d01d8eb668c23f017e5159ade77f7ca12fca913c40fe150d938',
            's002' => 'eb873b77bdd5b32e4d8a396893ac1248746bc79ac052bcf565d0c11b35f5658c',
            's003' => '3d12bd00c6da2024ad061c06046ed790a9524bb8dc4a0c1d5bb1252238415f16',
            's004' => '7360a3645c3b345bfb31fab9e0ccd838793677d255c4a170ef005d2135eca39c',
            's005' => '73c8068c254b48b74ed8cabba2bd66d1073d96dd9af6c3f2d76712ee24cca0ad',
            's006' => 'ed8c4f4fc91c171b99b10c3e1ed5c72267f6ac06882f5d0d8120cea9c9d4bf79',
        ]);
    });
});

describe('engine pinned per run (M1)', function (): void {
    it('refuses «Tornar oficial» while a render or comparison step is pending, running or refused by the queue', function (string $status, ?string $error): void {
        $video = t16cCompared();
        $step = RenderSteps::sceneSteps($video, PipelineStepName::RenderCompare)[2];
        $step->forceFill(['status' => PipelineStepStatus::from($status), 'error' => $error])->save();

        expect(t16c()->officialBlockers($video))->toBe([RenderProduction::UNFINISHED_RENDER_BLOCKER])
            ->and(fn () => t16c()->makeOfficial($video))->toThrow(RenderBlocked::class, 'Termine ou refaça o render antes de trocar o renderizador.')
            ->and($video->refresh()->renderer)->toBe(Renderer::HyperFrames);
    })->with([
        'pending' => ['pending', null],
        'running' => ['running', null],
        'queue unavailable' => ['failed', VideoProduction::QUEUE_UNAVAILABLE],
    ]);

    it('allows «Tornar oficial» after a step failed for another reason', function (): void {
        $video = t16cCompared();
        RenderSteps::sceneSteps($video)[0]->forceFill(['status' => PipelineStepStatus::Failed, 'error' => 'Render da cena s001: falhou.'])->save();

        expect(t16c()->officialBlockers($video))->toBe([])
            ->and(t16c()->makeOfficial($video))->toBe(Renderer::Remotion);
    });

    it('drops a polling state of another engine when the renderer flips mid-poll, and deletes no row of the other engine', function (): void {
        $video = t16cOfficial();
        t16c()->startComparison($video);
        // The comparison scene is submitted to Remotion and still running in the service.
        RenderFakes::fakeService();
        $step = RenderSteps::sceneSteps($video, PipelineStepName::RenderCompare)[4];
        t16cRunScene($step);
        expect(RenderSteps::state($step)['engine'] ?? null)->toBe('remotion');

        $official = app(RenderAssets::class)->scene($video, 's005', Renderer::HyperFrames);
        $rows = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Render)->pluck('id')->sort()->values()->all();

        // Forced flip (not through «Tornar oficial»): the comparison of a Remotion video is HyperFrames now.
        Video::query()->whereKey($video->getKey())->update(['renderer' => Renderer::Remotion->value]);
        t16cFakeDone();
        $posts = count(t16cPosts('/renders'));
        t16cRunScene($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(RenderSteps::state($step))->toBeNull()
            // The HyperFrames scene of the video is kept as it is: nothing rendered, no row removed, no Remotion row stored.
            ->and(count(t16cPosts('/renders')))->toBe($posts)
            ->and(Asset::query()->whereKey($official?->getKey())->exists())->toBeTrue()
            ->and(Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Render)->pluck('id')->sort()->values()->all())->toBe($rows)
            ->and(app(RenderAssets::class)->scene($video->refresh(), 's005', Renderer::Remotion))->toBeNull();
    });

    it('keeps polling with the engine of the submitted state', function (): void {
        $video = t16cOfficial();
        t16c()->startComparison($video);
        RenderFakes::fakeService();
        $step = RenderSteps::sceneSteps($video, PipelineStepName::RenderCompare)[0];
        t16cRunScene($step);

        // The service finished the queued job (its file is on the volume).
        Storage::disk('local')->put((string) (RenderSteps::state($step)['output'] ?? ''), 'MP4');
        t16cFakeDone();
        t16cRunScene($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(app(RenderAssets::class)->scene($video, 's001', Renderer::Remotion)?->meta['engine'])->toBe('remotion')
            ->and(RenderSteps::lastEngine($step))->toBe(Renderer::Remotion);
    });

    it('drops an assembly state of another engine', function (): void {
        $video = t16cOfficial();
        $assembly = RenderSteps::assemblyStep($video) ?? throw new RuntimeException;
        RenderSteps::putState($assembly, ['id' => 'final-x', 'engine' => 'remotion']);

        expect(RenderSteps::stateFor($assembly, Renderer::HyperFrames))->toBeNull()
            ->and(RenderSteps::state($assembly))->toBeNull()
            ->and(RenderSteps::lastSubmitted($assembly))->toBeNull();

        RenderSteps::putState($assembly, ['id' => 'final-y']);
        expect(RenderSteps::stateFor($assembly, Renderer::HyperFrames)['id'] ?? null)->toBe('final-y');
    });

    it('works the other way round: Remotion official, HyperFrames comparison, swap back and forth', function (): void {
        $video = t16cCompared(t16cRemotionVideo());

        expect(app(RenderAssets::class)->final($video)?->meta['engine'])->toBe('remotion')
            ->and(app(RenderAssets::class)->comparison($video)?->meta['engine'])->toBe('hyperframes')
            ->and(collect(array_slice(t16cPosts('/renders'), 6))->pluck('engine')->unique()->all())->toBe([null]);

        expect(t16c()->makeOfficial($video))->toBe(Renderer::HyperFrames);
        $video->refresh();
        expect(app(RenderAssets::class)->final($video)?->meta['engine'])->toBe('hyperframes')
            ->and(t16c()->finalIsStale($video))->toBeFalse()
            ->and(t16c()->comparisonIsStale($video))->toBeFalse()
            ->and(t16c()->comparisonBlockers($video))->toBe([]);

        expect(t16c()->makeOfficial($video))->toBe(Renderer::Remotion)
            ->and(app(RenderAssets::class)->final($video->refresh())?->meta['engine'])->toBe('remotion')
            ->and($video->renderer)->toBe(Renderer::Remotion);
    });

    it('sends 127 frames with a duration equal to frames / fps within 1 µs', function (): void {
        $video = RenderFakes::readyVideo(durations: [3_883, 500, 500, 500, 500, 500]);
        $video->forceFill(['renderer' => Renderer::Remotion])->save();
        t16c()->start($video);

        t16cRunScene(RenderSteps::sceneSteps($video)[0]);
        $body = json_decode(t16cPosts('/renders')[0]->body(), true);

        expect($body['frames'])->toBe(127)
            ->and(abs((float) $body['variables']['duration_s'] - 127 / 30))->toBeLessThan(1e-6);
    });

    it('refuses the official «Renderizar» and every audio, image and music redo while a comparison runs', function (): void {
        $video = t16cOfficial();
        Bus::fake();
        t16c()->startComparison($video);

        expect(fn () => t16c()->start($video))->toThrow(RenderBlocked::class, 'O render deste vídeo está em andamento: aguarde terminar.');

        $audio = PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Audio)->where('scene_key', 's001')->sole();
        $image = PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Visual)->where('scene_key', 's005')->sole();
        $music = PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Music)->sole();

        foreach ([
            'audio' => fn () => app(AudioProduction::class)->redo($audio),
            'image' => fn () => app(VisualProduction::class)->redo($image),
            'music' => fn () => app(MusicProduction::class)->redo($music),
        ] as $name => $call) {
            try {
                $call();
                $this->fail("No exception for {$name}.");
            } catch (RenderInProgress $exception) {
                expect($exception->getMessage())->toBe('Aguarde o render terminar.');
            }
        }
    });
});

describe('Remotion bundle in the hash (M2)', function (): void {
    it('hashes the Remotion scenes with the version and the bundle, and stores both on the final', function (): void {
        $video = RenderFakes::readyVideo();
        $other = str_repeat('c', 64);

        expect(app(RendererHealthCheck::class)->engineVersion(Renderer::Remotion))->toBe(RenderFakes::REMOTION_BUILD)
            ->and(array_intersect(
                app(ScenePlanner::class)->hashes($video, RenderFakes::REMOTION.'+'.$other, Renderer::Remotion),
                app(ScenePlanner::class)->hashes($video, RenderFakes::REMOTION_BUILD, Renderer::Remotion),
            ))->toBe([])
            ->and(RendererHealthCheck::versionLabel(Renderer::Remotion, RenderFakes::REMOTION_BUILD))->toBe(RenderFakes::REMOTION_LABEL)
            ->and(RendererHealthCheck::versionLabel(Renderer::HyperFrames, '0.10.15'))->toBe('0.10.15');

        $video = t16cCompared($video);
        expect(app(RenderAssets::class)->comparison($video)?->meta)->toMatchArray([
            'engine_version' => RenderFakes::REMOTION_LABEL,
            'engine_build' => RenderFakes::REMOTION_BUILD,
        ]);
    });

    it('blocks Remotion and its planning without the bundle, and keeps HyperFrames working', function (): void {
        RenderFakes::fakeService(remotionBundle: null);
        $remotion = t16cRemotionVideo();

        expect(app(RendererHealthCheck::class)->engineVersion(Renderer::Remotion))->toBeNull()
            ->and(t16c()->blockers($remotion))->toBe(['O renderer não tem o bundle do Remotion (remotion_bundle ausente no /health): reconstrua e suba o serviço com «docker compose up -d --build renderer».'])
            ->and(fn () => app(ScenePlanner::class)->plan($remotion))->toThrow(ScenePlanException::class, 'não informou a versão do Remotion');

        // The service answers 503 (`ok: false`) because of the bundle; HyperFrames renders anyway.
        $hyperframes = RenderFakes::readyVideo();
        expect(t16c()->blockers($hyperframes))->toBe([]);

        t16cFakeDone(remotionBundle: null);
        t16c()->start($hyperframes);
        t16cRender($hyperframes, PipelineStepName::Render, 'officialfinal01');

        expect($hyperframes->refresh()->status)->toBe(VideoStatus::Review)
            ->and(app(RenderAssets::class)->final($hyperframes))->not->toBeNull()
            ->and(t16c()->comparisonBlockers($hyperframes))->toBe(['O renderer não tem o bundle do Remotion (remotion_bundle ausente no /health): reconstrua e suba o serviço com «docker compose up -d --build renderer».']);
    });

    it('marks the comparison stale when the bundle changes, and refuses «Tornar oficial» (L2)', function (): void {
        $video = t16cCompared();
        t16cFakeDone(remotionBundle: str_repeat('d', 64));
        t16cForgetHealth();

        expect(t16c()->finalIsStale($video))->toBeFalse()
            ->and(t16c()->comparisonIsStale($video))->toBeTrue()
            ->and(t16c()->finalIsStale($video, app(RenderAssets::class)->comparison($video)))->toBeTrue()
            ->and(t16c()->officialBlockers($video))->toBe([RenderProduction::STALE_COMPARISON])
            ->and(fn () => t16c()->makeOfficial($video))->toThrow(RenderBlocked::class, 'Comparação desatualizada')
            ->and($video->refresh()->renderer)->toBe(Renderer::HyperFrames)
            // The official final does not depend on the comparison: a new comparison may start.
            ->and(t16c()->comparisonBlockers($video))->toBe([]);
    });
});

describe('comparable timings (M3)', function (): void {
    it('counts rendered and reused scenes and sums their render time, kept across reuse', function (): void {
        $video = t16cCompared();
        $first = app(RenderAssets::class)->comparison($video)?->meta ?? [];

        expect($first)->toMatchArray(['rendered_scenes' => 6, 'reused_scenes' => 0])
            ->and($first['scenes_seconds_sum'])->toEqual(75)
            ->and($first['scenes_seconds_wall'])->toBeNumeric()
            ->and($first['render_seconds'])->toBe($first['scenes_seconds_wall']);

        // Again: every Remotion scene is the video's own (kept), nothing is rendered.
        t16c()->startComparison($video);
        t16cRender($video, PipelineStepName::RenderCompare, 'comparison02');
        $second = app(RenderAssets::class)->comparison($video)?->meta ?? [];

        expect($second)->toMatchArray(['rendered_scenes' => 0, 'reused_scenes' => 6])
            ->and($second['scenes_seconds_sum'])->toEqual(75);

        $html = (string) RenderFigures::comparison(app(RenderAssets::class)->final($video) ?? new Asset, app(RenderAssets::class)->comparison($video) ?? new Asset);
        expect($html)->toContain('Cenas renderizadas / reaproveitadas')
            ->and($html)->toContain('6 / 0')
            ->and($html)->toContain('0 / 6')
            ->and($html)->toContain('Tempo das cenas (relógio)')
            ->and($html)->toContain('Tempo das cenas (soma por cena)')
            ->and($html)->toContain('1 min 15 s')
            ->and($html)->toContain('(reaproveitado)');
    });

    it('counts the comparison scenes as reused once they became official', function (): void {
        $video = t16cCompared();
        t16c()->makeOfficial($video);
        t16c()->start($video->refresh());
        t16cRender($video, PipelineStepName::Render, 'officialfinal02');

        expect(app(RenderAssets::class)->final($video)?->meta)->toMatchArray(['engine' => 'remotion', 'rendered_scenes' => 0, 'reused_scenes' => 6]);
    });

    it('counts a scene reused from another video as reused, with the render time of its source', function (): void {
        $first = t16cOfficial();
        $second = t16cOfficial(RenderFakes::readyVideoOf($first->scriptRevision ?? throw new RuntimeException));

        expect(app(RenderAssets::class)->final($second)?->meta)->toMatchArray(['rendered_scenes' => 0, 'reused_scenes' => 6])
            ->and(app(RenderAssets::class)->final($second)?->meta['scenes_seconds_sum'])->toEqual(75);
    });

    it('never stores a negative or invented time when the service sends no times', function (): void {
        $video = t16cOfficial();
        t16cFakeDone(times: false);
        t16c()->startComparison($video);
        foreach (RenderSteps::sceneSteps($video, PipelineStepName::RenderCompare) as $step) {
            t16cRunScene($step);
            $step->refresh()->forceFill(['started_at' => null])->save();
        }
        t16cRunAssembly(RenderSteps::assemblyStep($video, PipelineStepName::RenderCompare) ?? throw new RuntimeException, 'comparison01');

        $meta = app(RenderAssets::class)->comparison($video)?->meta ?? [];
        $scene = app(RenderAssets::class)->scene($video, 's001', Renderer::Remotion)?->meta ?? [];

        expect($meta['scenes_seconds_wall'])->toBeNull()
            ->and($meta['render_seconds'])->toBeNull()
            ->and($meta['assembly_seconds'])->toBeGreaterThanOrEqual(0)
            ->and($meta['scenes_seconds_sum'])->toBeGreaterThanOrEqual(0)
            ->and($scene['render_seconds'])->toBeGreaterThanOrEqual(0)
            ->and(RenderSteps::secondsBetween(now()->toImmutable(), now()->toImmutable()->subMinute()))->toBe(0.0)
            ->and(RenderSteps::secondsBetween(null, now()))->toBeNull();
    });
});

describe('availability per engine (L1)', function (): void {
    it('needs the HyperFrames tools for HyperFrames and the Remotion ones for Remotion', function (): void {
        $check = app(RendererHealthCheck::class);
        $health = static fn (array $fields): array => [
            'ok' => false, 'reachable' => true, 'problem' => 'x',
            'hyperframes' => '0.10.15', 'ffmpeg' => '8', 'chromium' => '140', 'remotion' => '4.0.400', 'remotion_bundle' => RenderFakes::REMOTION_BUNDLE,
            ...$fields,
        ];

        Cache::put(RendererHealthCheck::CACHE_KEY, $health(['remotion' => null, 'remotion_bundle' => null]), 60);
        expect($check->engineProblem(Renderer::HyperFrames))->toBeNull()
            ->and($check->engineProblem(Renderer::Remotion))->toBe('O renderer não tem o Remotion (imagem anterior à T16a?): reconstrua e suba o serviço com «docker compose up -d --build renderer».');

        Cache::put(RendererHealthCheck::CACHE_KEY, $health(['hyperframes' => null]), 60);
        expect($check->engineProblem(Renderer::Remotion))->toBeNull()
            ->and($check->engineProblem(Renderer::HyperFrames))->toBe('O renderer não está disponível (ferramenta ausente: hyperframes): suba o serviço com «docker compose up -d renderer».');

        Cache::put(RendererHealthCheck::CACHE_KEY, $health(['chromium' => null]), 60);
        expect($check->engineProblem(Renderer::HyperFrames))->toContain('ferramenta ausente: chromium')
            ->and($check->engineProblem(Renderer::Remotion))->toContain('ferramenta ausente: chromium');

        // Nothing missing but `ok: false`, or no answer at all: the problem text is shown.
        Cache::put(RendererHealthCheck::CACHE_KEY, $health(['problem' => 'o renderer respondeu «ok: false» sem dizer o que falta']), 60);
        expect($check->engineProblem(Renderer::HyperFrames))->toBe('O renderer não está disponível (o renderer respondeu «ok: false» sem dizer o que falta): suba o serviço com «docker compose up -d renderer».');

        Cache::put(RendererHealthCheck::CACHE_KEY, [...$health([]), 'reachable' => false, 'problem' => 'Connection refused', ...array_fill_keys(['hyperframes', 'ffmpeg', 'chromium', 'remotion', 'remotion_bundle'], null)], 60);
        expect($check->engineProblem(Renderer::Remotion))->toBe('O renderer não está disponível (Connection refused): suba o serviço com «docker compose up -d renderer».');
    });

    it('reads remotion_bundle from /health, and keeps HyperFrames working on a 503 caused by Remotion', function (): void {
        expect(RendererHealth::fromApi(['ok' => true, 'remotion_bundle' => RenderFakes::REMOTION_BUNDLE])->remotionBundle)->toBe(RenderFakes::REMOTION_BUNDLE)
            ->and(RendererHealth::fromApi(['ok' => true, 'remotion_bundle' => 'not-a-hash'])->remotionBundle)->toBeNull();

        RenderFakes::fakeService(remotion: null, remotionBundle: null);
        $health = app(RendererHealthCheck::class)->current();

        expect($health['ok'])->toBeFalse()
            ->and($health['reachable'])->toBeTrue()
            ->and($health['problem'])->toBe('ferramenta ausente: remotion, remotion_bundle')
            ->and(t16c()->blockers(RenderFakes::readyVideo()))->toBe([])
            ->and(t16c()->blockers(t16cRemotionVideo()))->toBe(['O renderer não tem o Remotion (imagem anterior à T16a?): reconstrua e suba o serviço com «docker compose up -d --build renderer».']);
    });
});

describe('«Tornar oficial» (L4) and its lock', function (): void {
    it('moves a producing video with an up-to-date new final to review', function (): void {
        $video = t16cCompared();
        $video->forceFill(['status' => VideoStatus::Producing])->save();

        t16c()->makeOfficial($video);

        expect($video->refresh()->status)->toBe(VideoStatus::Review);
    });

    it('keeps the review status of a video that was not producing', function (): void {
        $video = t16cCompared();
        expect($video->status)->toBe(VideoStatus::Review);

        t16c()->makeOfficial($video);

        expect($video->refresh()->status)->toBe(VideoStatus::Review);
    });

    it('refuses a second «Tornar oficial» while the first holds the lock', function (): void {
        $video = t16cCompared();
        $lock = Cache::lock(RenderProduction::startLockKey((string) $video->getKey()), 30);
        $lock->get();

        expect(fn () => t16c()->makeOfficial($video))->toThrow(RenderBlocked::class, 'já está sendo iniciado agora')
            ->and($video->refresh()->renderer)->toBe(Renderer::HyperFrames);
        $lock->release();
    });
});

describe('finals, upload and reuse', function (): void {
    it('never changes canUpload through a comparison, nor after the swap', function (): void {
        $video = t16cOfficial();
        $option = RenderFakes::asset($video, null, AssetType::Thumbnail, null, "thumbnails/{$video->getKey()}/options/x-left.png", 'PNG', ['kind' => 'option', 'layout' => 'left']);
        $video->forceFill(['thumbnail_asset_id' => $option->getKey()])->save();
        expect($video->refresh()->canUpload())->toBeTrue();

        Bus::fake();
        t16c()->startComparison($video);
        expect($video->refresh()->canUpload())->toBeTrue();

        t16cFakeDone();
        t16cRender($video, PipelineStepName::RenderCompare, 'comparison01');
        expect($video->refresh()->canUpload())->toBeTrue();

        // A stale comparison does not block the upload of an up-to-date official final.
        t16cFakeDone(remotionBundle: str_repeat('e', 64));
        t16cForgetHealth();
        expect(t16c()->comparisonIsStale($video))->toBeTrue()
            ->and($video->refresh()->canUpload())->toBeTrue();

        t16cFakeDone();
        t16cForgetHealth();
        t16c()->makeOfficial($video);
        expect($video->refresh()->canUpload())->toBeTrue()
            ->and($video->renderer)->toBe(Renderer::Remotion);
    });

    it('keeps the scene files another video reuses when a comparison is replaced', function (): void {
        $first = t16cCompared();
        $second = t16cCompared(RenderFakes::readyVideoOf($first->scriptRevision ?? throw new RuntimeException));
        $shared = app(RenderAssets::class)->scene($second, 's005', Renderer::Remotion);

        expect($shared?->meta['reused_from_asset_id'])->not->toBeNull()
            ->and($shared?->path)->toBe(app(RenderAssets::class)->scene($first, 's005', Renderer::Remotion)?->path);

        // A new image for s005 in the first video: its final and its comparison are rendered again.
        $image = Asset::query()->where('video_id', $first->getKey())->where('type', AssetType::Visual)->where('scene_key', 's005')->sole();
        Storage::disk('local')->put($image->path, VisualFakes::jpeg(40, 22));
        $image->forceFill(['checksum' => hash('sha256', (string) Storage::disk('local')->get($image->path))])->save();
        t16c()->start($first);
        t16cRender($first, PipelineStepName::Render, 'officialfinal02');
        t16c()->startComparison($first);
        t16cRender($first, PipelineStepName::RenderCompare, 'comparison02');

        expect(app(RenderAssets::class)->scene($first, 's005', Renderer::Remotion)?->path)->not->toBe($shared?->path)
            ->and(Storage::disk('local')->exists((string) $shared?->path))->toBeTrue()
            ->and(Asset::query()->whereKey($shared?->getKey())->exists())->toBeTrue()
            ->and(Storage::disk('local')->exists((string) app(RenderAssets::class)->comparison($second)?->path))->toBeTrue()
            ->and(t16c()->comparisonIsStale($second))->toBeFalse();
    });

    it('counts rows without meta.engine as HyperFrames', function (): void {
        $video = t16cOfficial();
        foreach (Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Render)->get() as $asset) {
            $meta = RenderAssets::meta($asset);
            unset($meta['engine'], $meta['engine_version'], $meta['engine_build']);
            $asset->forceFill(['meta' => $meta])->save();
        }

        $final = app(RenderAssets::class)->final($video);
        expect($final === null ? null : RenderAssets::engine($final))->toBe(Renderer::HyperFrames)
            ->and(app(RenderAssets::class)->scene($video, 's001', Renderer::HyperFrames))->not->toBeNull()
            ->and(app(RenderAssets::class)->scene($video, 's001', Renderer::Remotion))->toBeNull()
            ->and(t16c()->finalIsStale($video))->toBeFalse()
            ->and(RenderFigures::engineLabel(RenderAssets::meta($final ?? new Asset)))->toBe('HyperFrames '.RenderFakes::HYPERFRAMES)
            ->and(t16c()->plan($video)->reusedCount())->toBe(6);
    });
});

describe('panel (L2, L3, L5)', function (): void {
    beforeEach(function (): void {
        config()->set('services.elevenlabs.key', 'sk_test_t16c_render_panel');
        AudioFakes::fakeApi();
        $this->actingAs(User::factory()->create());
    });

    it('escapes the warnings in the comparison table and keeps the players out of Livewire morphing', function (): void {
        $video = t16cCompared();
        $comparison = app(RenderAssets::class)->comparison($video) ?? throw new RuntimeException;
        $comparison->forceFill(['meta' => [...RenderAssets::meta($comparison), 'warnings' => [['code' => 'odd', 'message' => '<script>alert(1)</script>']]]])->save();

        $html = (string) RenderFigures::comparison(app(RenderAssets::class)->final($video) ?? new Asset, $comparison);

        expect($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
            ->and($html)->not->toContain('<script>alert(1)')
            ->and($html)->toContain('<div wire:ignore x-data=');

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('wire:ignore x-data=', false);
    });

    it('flags a stale comparison on the section and disables «Tornar oficial» with the reason', function (): void {
        $video = t16cCompared();
        t16cFakeDone(remotionBundle: str_repeat('f', 64));
        t16cForgetHealth();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertSee('Comparação desatualizada')
            ->assertActionVisible('makeOfficial')
            ->assertActionDisabled('makeOfficial');

        expect(t16c()->officialBlockers($video))->toBe([RenderProduction::STALE_COMPARISON]);
    });

    it('shows the engine each scene and assembly step last ran with', function (): void {
        $video = t16cCompared();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertSee('Motor')
            ->assertSee('Concluída · HyperFrames')
            ->assertSee('Montagem da comparação')
            ->assertSee('Concluída · Remotion');

        $html = (string) RenderFigures::scenes($video, RenderSteps::sceneSteps($video, PipelineStepName::RenderCompare), ['s001', 's002', 's003', 's004', 's005', 's006']);
        expect(substr_count($html, '<td>Remotion</td>'))->toBe(6);

        // Without the remembered engine (cache gone), the engine of the asset the step produced.
        foreach (RenderSteps::sceneSteps($video) as $step) {
            Cache::forget(RenderSteps::engineKey($step));
        }
        $html = (string) RenderFigures::scenes($video, RenderSteps::sceneSteps($video), ['s001', 's002', 's003', 's004', 's005', 's006']);
        expect(substr_count($html, '<td>HyperFrames</td>'))->toBe(6);
    });
});
