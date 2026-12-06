<?php

declare(strict_types=1);

use App\Domain\Production\VideoProduction;
use App\Domain\Render\RenderAssets;
use App\Domain\Render\RenderBlocked;
use App\Domain\Render\RenderDispatchFailed;
use App\Domain\Render\RenderProduction;
use App\Domain\Render\RenderSteps;
use App\Domain\Render\ScenePlanner;
use App\Domain\Render\SceneRenderRunner;
use App\Domain\Render\VideoAssemblyRunner;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\Renderer;
use App\Enums\VideoStatus;
use App\Jobs\Render\AssembleVideo;
use App\Jobs\Render\RenderScene;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RenderFakes;
use Tests\Support\UnavailableQueue;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    RenderFakes::configure();
    RenderFakes::fakeService();
});

function renders(): RenderProduction
{
    return app(RenderProduction::class);
}

function renderStep(Video $video, ?string $sceneKey): PipelineStep
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Render)->where('scene_key', $sceneKey)->sole();
}

/**
 * Runs the scene job once with fake queue interactions (release/fail are recorded, not sent).
 */
function runScene(PipelineStep $step): RenderScene
{
    $job = (new RenderScene((string) $step->getKey()))->withFakeQueueInteractions();
    $job->handle(app(SceneRenderRunner::class), renders());

    return $job;
}

function runAssembly(PipelineStep $step, string $name = '01jfinalfinalfinalfinalfin'): AssembleVideo
{
    $job = (new AssembleVideo((string) $step->getKey(), strtolower($name)))->withFakeQueueInteractions();
    $job->handle(app(VideoAssemblyRunner::class));

    return $job;
}

/**
 * A ready video whose render was started with the bus faked.
 */
function startedRender(?Video $video = null): Video
{
    Bus::fake();
    $video ??= RenderFakes::readyVideo();
    renders()->start($video);

    return $video->refresh();
}

/**
 * Service where every scene render is done at once: the output file is written on the faked disk.
 */
function fakeDoneRenders(): void
{
    RenderFakes::fakeService(renders: function (Request $request): mixed {
        $body = $request->method() === 'POST' ? $request->data() : null;
        $output = is_array($body) ? (string) $body['output'] : null;
        if ($output !== null) {
            Storage::disk('local')->put($output, 'MP4-'.$body['id']);
        }

        return Http::response(RenderFakes::status($body['id'] ?? basename($request->url()), 'done', [
            'output' => $output, 'duration_ms' => 1000, 'size_bytes' => 9,
        ]), $output === null ? 200 : 202);
    });
}

/**
 * A video whose scenes are rendered (assets on disk) and whose assembly step is pending (its job queued, bus faked).
 */
function renderedVideo(bool $withMusic = true): Video
{
    Bus::fake();
    $video = RenderFakes::readyVideo(withMusic: $withMusic);
    renders()->start($video);
    fakeDoneRenders();
    foreach (renders()->renderSteps($video) as $step) {
        if ($step->scene_key !== null) {
            runScene($step);
        }
    }

    return $video->refresh();
}

describe('«Renderizar» (start)', function (): void {
    it('creates one render step per scene and one for the assembly, and queues the scenes', function (): void {
        $video = startedRender();
        $steps = renders()->renderSteps($video);

        expect(array_map(fn (PipelineStep $step): ?string => $step->scene_key, $steps))->toBe(['s001', 's002', 's003', 's004', 's005', 's006', null])
            ->and(collect($steps)->pluck('status')->unique()->all())->toBe([PipelineStepStatus::Pending])
            ->and(collect($steps)->pluck('estimated_cost_usd')->unique()->all())->toBe([null])
            ->and($video->status)->toBe(VideoStatus::Producing);
        Bus::assertDispatchedTimes(RenderScene::class, 6);
        Bus::assertNotDispatched(AssembleVideo::class);
    });

    it('resets the same steps on «Renderizar de novo», never creating new ones', function (): void {
        $video = startedRender();
        $s001 = renderStep($video, 's001');
        $s001->forceFill(['status' => PipelineStepStatus::Failed, 'error' => 'boom', 'attempts' => 1])->save();
        PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Render)->where('scene_key', '!=', 's001')
            ->update(['status' => PipelineStepStatus::Done->value]);
        (new UniqueLock(app(Repository::class)))->release(new RenderScene((string) $s001->getKey()));
        $video->forceFill(['status' => VideoStatus::Review])->save();

        renders()->start($video);

        expect(renders()->renderSteps($video))->toHaveCount(7)
            ->and($s001->refresh()->status)->toBe(PipelineStepStatus::Pending)
            ->and($s001->error)->toBeNull()
            ->and($s001->attempts)->toBe(1)
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing);
    });

    it('is refused while a step is not done, for Remotion, for a running render and when the renderer is down', function (): void {
        $video = RenderFakes::readyVideo();
        PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Visual)->where('scene_key', 's005')
            ->update(['status' => PipelineStepStatus::Failed->value]);
        PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Captions)
            ->update(['status' => PipelineStepStatus::Running->value]);
        $video->forceFill(['renderer' => Renderer::Remotion])->save();

        expect(renders()->blockers($video))->toBe([
            'Remotion chega na T16: por enquanto só o HyperFrames renderiza. Troque o renderizador do canal ou o «renderer» do roteiro.',
            'Ainda há etapas por concluir: visuais (1 de 3), legendas (1 de 1).',
        ]);

        $ready = startedRender();
        expect(renders()->blockers($ready))->toBe(['O render deste vídeo está em andamento: aguarde terminar.']);

        RenderFakes::fakeService(healthy: false);
        Cache::forget(RenderProduction::HEALTH_CACHE_KEY);
        expect(renders()->blockers(RenderFakes::readyVideo()))->toBe([
            'O renderer não está disponível (ferramenta ausente: ffmpeg): suba o serviço com «docker compose up -d renderer».',
        ]);
    });

    it('needs the music step only when the video has one', function (): void {
        expect(renders()->blockers(RenderFakes::readyVideo(withMusic: false)))->toBe([]);

        $video = RenderFakes::readyVideo();
        PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Music)->update(['status' => PipelineStepStatus::Paused->value]);

        expect(renders()->blockers($video))->toBe(['Ainda há etapas por concluir: trilha musical (1 de 1).']);
    });

    it('caches the renderer health for 30 s', function (): void {
        renders()->blockers(RenderFakes::readyVideo());
        renders()->blockers(RenderFakes::readyVideo());

        expect(RenderFakes::requests('/health'))->toHaveCount(1);
    });

    it('throws RenderBlocked and changes nothing when blocked', function (): void {
        Bus::fake();
        $video = RenderFakes::readyVideo();
        $video->forceFill(['renderer' => Renderer::Remotion])->save();

        expect(fn () => renders()->start($video))->toThrow(RenderBlocked::class, 'Remotion chega na T16');
        expect(renders()->renderSteps($video))->toBe([]);
        Bus::assertNothingDispatched();
    });

    it('plans the scenes to render and the reused ones, with time and disk estimates', function (): void {
        $plan = renders()->plan(RenderFakes::readyVideo());

        // 171 frames = 5.7 s; × 2 s per second → 12 s.
        expect($plan->sceneCount())->toBe(6)
            ->and($plan->reusedCount())->toBe(0)
            ->and($plan->toRenderCount())->toBe(6)
            ->and($plan->totalFrames())->toBe(171)
            ->and($plan->estimatedSeconds())->toBe(12)
            // 5.7 s × 20 Mbit/s / 8 + 5.7 s × 8.384 Mbit/s / 8.
            ->and($plan->estimatedDiskBytes())->toBe((int) ceil(5.7 * 20_000_000 / 8 + 5.7 * 8_384_000 / 8));
    });
});

describe('RenderScene', function (): void {
    it('submits the composition with id scene-<input_hash> and polls by releasing itself', function (): void {
        $video = startedRender();
        $step = renderStep($video, 's001');
        $planned = app(ScenePlanner::class)->planScene($video, 's001');

        runScene($step)->assertReleased(delay: 10);

        $post = RenderFakes::requests('/renders')[0];
        expect($post->method())->toBe('POST')
            ->and($post['id'])->toBe('scene-'.$planned?->inputHash)
            ->and($post['composition_dir'])->toBe("renders/{$video->getKey()}/scenes/s001/{$planned?->inputHash}/composition")
            ->and($post['output'])->toBe("renders/{$video->getKey()}/scenes/s001/{$planned?->inputHash}/scene.mp4")
            ->and($post['quality'])->toBe('high')
            ->and($post['video_bitrate'])->toBe('20M')
            ->and($post['fps'])->toBe(30)
            ->and(json_decode($post->body(), true)['variables']['duration_s'])->toBe(0.866667)
            ->and($post->header('X-Renderer-Token'))->toBe([RenderFakes::TOKEN])
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Running)
            ->and($step->attempts)->toBe(1)
            ->and(Storage::disk('local')->exists($post['composition_dir'].'/index.html'))->toBeTrue();

        // Next poll: a status read, no second submit.
        runScene($step)->assertReleased(delay: 10);
        expect(array_map(fn (Request $request): string => $request->method(), RenderFakes::requests('/renders')))->toBe(['POST', 'GET'])
            ->and(RenderSteps::progress($step))->toBe(0.4);
    });

    it('submits again with the same id when its state was lost (idempotent)', function (): void {
        $video = startedRender();
        $step = renderStep($video, 's002');

        runScene($step);
        RenderSteps::forgetState($step);
        runScene($step);

        $posts = array_values(array_filter(RenderFakes::requests('/renders'), fn (Request $request): bool => $request->method() === 'POST'));
        expect($posts)->toHaveCount(2)
            ->and($posts[1]['id'])->toBe($posts[0]['id'])
            ->and($step->refresh()->attempts)->toBe(1);
    });

    it('uses a new id on a later attempt of the step', function (): void {
        $video = startedRender();
        $step = renderStep($video, 's002');
        $step->forceFill(['attempts' => 2])->save();

        runScene($step);

        expect(RenderFakes::requests('/renders')[0]['id'])->toEndWith('-a3');
    });

    it('stores the render asset and marks the step done', function (): void {
        $video = startedRender();
        $step = renderStep($video, 's003');
        fakeDoneRenders();

        runScene($step)->assertNotReleased();

        $asset = app(RenderAssets::class)->scene($video, 's003');
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($asset?->type)->toBe(AssetType::Render)
            ->and($asset?->meta['kind'])->toBe('scene')
            ->and($asset?->meta['frames'])->toBe(30)
            ->and($asset?->meta['duration_ms'])->toBe(1000)
            ->and($asset?->meta['size_bytes'])->toBe(9)
            ->and($asset?->meta['template'])->toBe('labeled_diagram')
            ->and($asset?->input_hash)->toBe(app(ScenePlanner::class)->planScene($video, 's003')?->inputHash)
            ->and($asset?->checksum)->toBe(hash('sha256', (string) Storage::disk('local')->get((string) $asset?->path)))
            ->and($video->costLedger()->count())->toBe(0);
    });

    it('fails the step with the service error and the end of its log', function (): void {
        $video = startedRender();
        $step = renderStep($video, 's004');
        RenderFakes::fakeService(renders: fn (Request $request): mixed => Http::response(RenderFakes::status((string) ($request['id'] ?? 'x'), 'failed', [
            'error' => 'hyperframes exited with code 1',
            'log_tail' => ['[render] frame 12', 'Error: composition crashed'],
        ]), 202));

        runScene($step)->assertNotReleased();

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toBe("Render da cena s004 falhou no renderer: hyperframes exited with code 1\nÚltimas linhas do log:\n[render] frame 12\nError: composition crashed")
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing)
            ->and(RenderSteps::state($step))->toBeNull();
    });

    it('fails on a refused request and waits on a server error', function (): void {
        $video = startedRender();
        RenderFakes::fakeService(renders: fn (): mixed => Http::response(['error' => ['code' => 'invalid_path', 'message' => 'composition_dir escapes MEDIA_ROOT']], 422));
        $refused = renderStep($video, 's001');
        runScene($refused)->assertNotReleased();

        RenderFakes::fakeService(renders: fn (): mixed => Http::response(['error' => ['code' => 'busy', 'message' => 'restarting']], 503));
        $waiting = renderStep($video, 's002');
        runScene($waiting)->assertReleased(delay: 30);

        expect($refused->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($refused->error)->toStartWith('Render da cena s001: o renderer recusou o pedido (Renderer HTTP 422 (invalid_path): composition_dir escapes MEDIA_ROOT).')
            ->and($waiting->refresh()->status)->toBe(PipelineStepStatus::Running);
    });

    it('gives up after the configured maximum wait', function (): void {
        config()->set('pipeline.render.max_wait_seconds', 600);
        $video = startedRender();
        $step = renderStep($video, 's001');
        runScene($step);
        $step->forceFill(['started_at' => now()->subSeconds(601)])->save();

        runScene($step)->assertNotReleased();

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toBe('Render da cena s001: o renderer não terminou em 10 min (limite pipeline.render.max_wait_seconds). Use «Renderizar de novo».');
    });

    it('submits again on the next poll when the service lost the job (404)', function (): void {
        $video = startedRender();
        $step = renderStep($video, 's001');
        runScene($step);
        RenderFakes::fakeService(renders: fn (Request $request): mixed => $request->method() === 'GET'
            ? Http::response(['error' => ['code' => 'not_found', 'message' => 'unknown id']], 404)
            : Http::response(RenderFakes::status((string) $request['id'], 'queued'), 200));

        runScene($step)->assertReleased(delay: 1);
        runScene($step)->assertReleased(delay: 10);

        expect(array_map(fn (Request $request): string => $request->method(), RenderFakes::requests('/renders')))->toBe(['POST', 'GET', 'POST']);
    });

    it('reuses a render with the same input hash without calling the service', function (): void {
        $video = startedRender();
        fakeDoneRenders();
        runScene(renderStep($video, 's005'));
        $original = app(RenderAssets::class)->scene($video, 's005');

        // A second video of the same channel and inputs (same image bytes, same durations).
        $second = RenderFakes::readyVideoOf(Video::query()->findOrFail($video->getKey())->scriptRevision()->firstOrFail());
        renders()->start($second);
        $before = count(RenderFakes::requests('/renders'));

        runScene(renderStep($second, 's005'))->assertNotReleased();

        $reused = app(RenderAssets::class)->scene($second, 's005');
        expect(count(RenderFakes::requests('/renders')))->toBe($before)
            ->and(renderStep($second, 's005')->status)->toBe(PipelineStepStatus::Done)
            ->and($reused?->path)->toBe($original?->path)
            ->and($reused?->meta['reused_from_asset_id'])->toBe($original?->getKey());
    });

    it('queues the assembly once when the last scenes finish together', function (): void {
        $video = startedRender();
        fakeDoneRenders();

        foreach (['s001', 's002', 's003', 's004', 's005'] as $sceneKey) {
            runScene(renderStep($video, $sceneKey));
        }
        Bus::assertNotDispatched(AssembleVideo::class);

        runScene(renderStep($video, 's006'));
        // Concurrent completions: the second one finds the assembly queued.
        expect(renders()->completeIfReady($video))->toBeFalse()
            ->and(renders()->completeIfReady($video))->toBeFalse();

        Bus::assertDispatchedTimes(AssembleVideo::class, 1);
    });

    it('marks the step failed when the job fails unexpectedly', function (): void {
        $video = startedRender();
        $step = renderStep($video, 's001');
        $step->forceFill(['status' => PipelineStepStatus::Running, 'started_at' => now()])->save();

        (new RenderScene((string) $step->getKey()))->failed(new RuntimeException('worker killed'));

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toBe('Render da cena s001: erro inesperado (RuntimeException): worker killed');
    });

    it('polls the queue until a deadline beyond the maximum wait', function (): void {
        $job = new RenderScene('x');

        expect($job->retryUntil()->getTimestamp())->toBeGreaterThan(now()->addSeconds(RenderSteps::maxWaitSeconds())->getTimestamp())
            ->and($job->uniqueFor)->toBeGreaterThan(RenderSteps::maxWaitSeconds())
            ->and($job->queue)->toBe('render')
            ->and($job->timeout)->toBe(120);
    });
});

describe('AssembleVideo', function (): void {
    it('sends the scenes in order with their frames, the narration and the track', function (): void {
        $video = renderedVideo();
        $step = renderStep($video, null);

        runAssembly($step)->assertReleased(delay: 10);

        $post = RenderFakes::requests('/assemblies')[0];
        $music = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Music)->sole();
        expect($post['id'])->toBe("final-{$video->getKey()}-1")
            ->and(array_column($post['scenes'], 'frames'))->toBe([26, 30, 30, 30, 30, 25])
            ->and($post['scenes'][0]['path'])->toBe(app(RenderAssets::class)->scene($video, 's001')?->path)
            ->and($post['narration'])->toBe("videos/{$video->getKey()}/narration.wav")
            ->and($post['music'])->toBe($music->path)
            ->and($post['output'])->toBe("renders/{$video->getKey()}/final/01jfinalfinalfinalfinalfin.mp4")
            ->and($post['fps'])->toBe(30)
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Running);
    });

    it('sends no music when the video has no track', function (): void {
        $video = renderedVideo(withMusic: false);

        runAssembly(renderStep($video, null));

        expect(RenderFakes::requests('/assemblies')[0]->data())->not->toHaveKey('music');
    });

    it('stores the final video with its loudness and moves the video to review, removing the old final', function (): void {
        $video = renderedVideo();
        $step = renderStep($video, null);
        $old = RenderFakes::asset($video, $step, AssetType::Render, null, "renders/{$video->getKey()}/final/old.mp4", 'old', ['kind' => 'final']);
        RenderFakes::fakeService(assemblies: function (Request $request): mixed {
            $output = (string) $request['output'];
            Storage::disk('local')->put($output, 'FINAL');

            return Http::response(RenderFakes::status((string) $request['id'], 'done', [
                'output' => $output, 'duration_ms' => 5700, 'size_bytes' => 5,
                'loudness' => ['integrated' => -14.1, 'true_peak' => -1.6, 'lra' => 5.2],
                'normalization_type' => 'linear',
                'warnings' => ['true peak −0,9 dBTP acima do alvo'],
                'video' => ['codec' => 'h264', 'profile' => 'High', 'width' => 1920, 'height' => 1080, 'fps' => 30, 'gop' => 15],
            ]), 202);
        });

        runAssembly($step)->assertNotReleased();

        $final = app(RenderAssets::class)->final($video);
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($video->refresh()->status)->toBe(VideoStatus::Review)
            ->and($final?->meta)->toMatchArray([
                'kind' => 'final', 'duration_ms' => 5700, 'size_bytes' => 5, 'frames' => 171,
                'loudness' => ['integrated' => -14.1, 'true_peak' => -1.6, 'lra' => 5.2],
                'normalization_type' => 'linear',
                'warnings' => ['true peak −0,9 dBTP acima do alvo'],
            ])
            ->and($final?->meta['video']['profile'])->toBe('High')
            ->and(Asset::query()->whereKey($old->getKey())->exists())->toBeFalse()
            ->and(Storage::disk('local')->exists($old->path))->toBeFalse()
            ->and(Storage::disk('local')->get((string) $final?->path))->toBe('FINAL');
    });

    it('fails with the error and the log tail; the video stays producing and the old final stays', function (): void {
        $video = renderedVideo();
        $step = renderStep($video, null);
        $old = RenderFakes::asset($video, $step, AssetType::Render, null, "renders/{$video->getKey()}/final/old.mp4", 'old', ['kind' => 'final']);
        RenderFakes::fakeService(assemblies: fn (Request $request): mixed => Http::response(RenderFakes::status((string) $request['id'], 'failed', [
            'error' => 'frame_mismatch: scene 3 has 29 frames, expected 30',
            'log_tail' => ['[video] concat', '[video] frame_mismatch'],
        ]), 202));

        runAssembly($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toBe("Montagem do vídeo final falhou no renderer: frame_mismatch: scene 3 has 29 frames, expected 30\nÚltimas linhas do log:\n[video] concat\n[video] frame_mismatch")
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing)
            ->and(Storage::disk('local')->exists($old->path))->toBeTrue();
    });

    it('waits while a scene is not rendered', function (): void {
        $video = startedRender();

        runAssembly(renderStep($video, null))->assertNotReleased();

        expect(renderStep($video, null)->status)->toBe(PipelineStepStatus::Pending)
            ->and(RenderFakes::requests('/assemblies'))->toBe([]);
    });
});

describe('stuck render steps («Retomar»)', function (): void {
    it('marks the scenes «Fila indisponível» when the queue refuses them, and «Retomar» queues them later', function (): void {
        $refuse = true;
        UnavailableQueue::install(function (mixed $job) use (&$refuse): bool {
            return $refuse;
        });
        $video = RenderFakes::readyVideo();

        try {
            renders()->start($video);
            $this->fail('No exception.');
        } catch (RenderDispatchFailed $failed) {
            expect($failed->failedSteps)->toBe(6)
                ->and($failed->getMessage())->toContain('6 etapa(s) ficaram como falha («Fila indisponível»)');
        }

        $scenes = RenderSteps::sceneSteps($video);
        expect(collect($scenes)->pluck('error')->unique()->all())->toBe([VideoProduction::QUEUE_UNAVAILABLE])
            ->and(app(VideoProduction::class)->hasStuckSteps($video))->toBeTrue();

        $refuse = false;
        $queued = app(VideoProduction::class)->requeueStuck($video);

        expect($queued)->toBe(6)
            ->and(collect(RenderSteps::sceneSteps($video))->pluck('status')->unique()->all())->toBe([PipelineStepStatus::Pending])
            ->and(array_filter(UnavailableQueue::$pushed, fn (mixed $job): bool => $job instanceof RenderScene))->toHaveCount(6);
    });

    it('finds scene steps whose job is gone and queues them again', function (): void {
        $video = startedRender();
        $step = renderStep($video, 's002');
        (new UniqueLock(app(Repository::class)))->release(new RenderScene((string) $step->getKey()));

        $stuck = app(VideoProduction::class)->stuckSteps($video);
        expect(array_map(fn (PipelineStep $s): string => (string) $s->getKey(), $stuck))->toBe([(string) $step->getKey()]);

        $queued = app(VideoProduction::class)->requeueStuck($video);

        expect($queued)->toBe(1)
            ->and(app(VideoProduction::class)->stuckSteps($video))->toBe([]);
        Bus::assertDispatchedTimes(RenderScene::class, 7);
    });

    it('recovers the steps the queue refused at «Renderizar»', function (): void {
        $video = startedRender();
        $step = renderStep($video, 's003');
        (new UniqueLock(app(Repository::class)))->release(new RenderScene((string) $step->getKey()));
        $step->forceFill(['status' => PipelineStepStatus::Failed, 'error' => VideoProduction::QUEUE_UNAVAILABLE])->save();

        expect(app(VideoProduction::class)->hasStuckSteps($video))->toBeTrue();

        app(VideoProduction::class)->requeueStuck($video);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Pending)
            ->and($step->error)->toBeNull();
        Bus::assertDispatchedTimes(RenderScene::class, 7);
    });

    it('queues the assembly when every scene is done but its job is gone', function (): void {
        $video = startedRender();
        PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Render)->whereNotNull('scene_key')
            ->update(['status' => PipelineStepStatus::Done->value]);

        expect(array_map(fn (PipelineStep $s): ?string => $s->scene_key, renders()->stuckSteps($video)))->toBe([null]);

        app(VideoProduction::class)->requeueStuck($video);

        Bus::assertDispatchedTimes(AssembleVideo::class, 1);
    });

    it('does not count a pending assembly as stuck while scenes render', function (): void {
        expect(renders()->stuckSteps(startedRender()))->toBe([]);
    });
});
