<?php

declare(strict_types=1);

use App\Domain\Audio\AudioProduction;
use App\Domain\Audio\NarrationAssembler;
use App\Domain\Audio\Wav;
use App\Domain\Music\MusicProduction;
use App\Domain\Production\VideoProduction;
use App\Domain\Render\RenderAssets;
use App\Domain\Render\RenderBlocked;
use App\Domain\Render\RenderDispatchFailed;
use App\Domain\Render\RenderInProgress;
use App\Domain\Render\RenderProduction;
use App\Domain\Render\RenderSteps;
use App\Domain\Render\ScenePlanner;
use App\Domain\Render\SceneRenderRunner;
use App\Domain\Render\VideoAssemblyRunner;
use App\Domain\Visuals\VisualProduction;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\Renderer;
use App\Enums\VideoStatus;
use App\Events\VideoAudioCompleted;
use App\Jobs\Audio\GenerateSceneAudio;
use App\Jobs\Music\GenerateMusic;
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
use Illuminate\Support\Facades\Event;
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

        // 201 frames = 6.7 s (5.7 s of narration + the 1 s tail); × 2 s per second → 14 s.
        expect($plan->sceneCount())->toBe(6)
            ->and($plan->reusedCount())->toBe(0)
            ->and($plan->toRenderCount())->toBe(6)
            ->and($plan->totalFrames())->toBe(201)
            ->and($plan->estimatedSeconds())->toBe(14)
            // 6.7 s × 20 Mbit/s / 8 + 6.7 s × 8.384 Mbit/s / 8.
            ->and($plan->estimatedDiskBytes())->toBe((int) ceil(6.7 * 20_000_000 / 8 + 6.7 * 8_384_000 / 8));
    });

    it('is refused for an approved or published video (L5)', function (VideoStatus $status): void {
        $video = RenderFakes::readyVideo();
        $video->forceFill(['status' => $status])->save();

        expect(renders()->blockers($video))->toBe([RenderProduction::APPROVED_BLOCKER]);
    })->with([VideoStatus::Approved, VideoStatus::Published]);
});

describe('RenderScene', function (): void {
    it('submits the composition with an id per step and attempt and polls by releasing itself', function (): void {
        $video = startedRender();
        $step = renderStep($video, 's001');
        $planned = app(ScenePlanner::class)->planScene($video, 's001');

        runScene($step)->assertReleased(delay: 10);

        $post = RenderFakes::requests('/renders')[0];
        expect($post->method())->toBe('POST')
            ->and($post['id'])->toBe(sprintf('scene-%s-%s-a1', substr((string) $planned?->inputHash, 0, 40), str_replace('-', '', (string) $step->getKey())))
            ->and(strlen((string) $post['id']))->toBeLessThanOrEqual(128)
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

    it('attaches to its submitted job when its state was lost, without a second submit', function (): void {
        $video = startedRender();
        $step = renderStep($video, 's002');

        runScene($step);
        $id = RenderSteps::state($step)['id'] ?? null;
        RenderSteps::forgetState($step);
        runScene($step)->assertReleased(delay: 10);

        $requests = RenderFakes::requests('/renders');
        expect(array_map(fn (Request $request): string => $request->method(), $requests))->toBe(['POST', 'GET'])
            ->and($requests[1]->url())->toEndWith('/renders/'.$id)
            ->and(RenderSteps::state($step)['id'] ?? null)->toBe($id)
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

    it('gives up after the maximum wait counted from the service start (M2)', function (): void {
        config()->set('pipeline.render.max_wait_seconds', 600);
        $video = startedRender();
        $step = renderStep($video, 's001');
        runScene($step);
        $id = (string) (RenderSteps::state($step)['id'] ?? '');

        // Running for 599 s in the service: keep polling.
        RenderFakes::fakeService(renders: fn (): mixed => Http::response(RenderFakes::status($id, 'running', ['started_at' => now()->subSeconds(599)->toIso8601String()])));
        runScene($step)->assertReleased(delay: 10);

        RenderFakes::fakeService(renders: fn (): mixed => Http::response(RenderFakes::status($id, 'running', ['started_at' => now()->subSeconds(601)->toIso8601String()])));
        runScene($step)->assertNotReleased();

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toBe('Render da cena s001: o renderer não terminou em 10 min (limite pipeline.render.max_wait_seconds). Use «Renderizar de novo».');
    });

    it('keeps polling a job queued in the service past the maximum wait, up to the queue wait (M2)', function (): void {
        config()->set('pipeline.render.max_wait_seconds', 600);
        config()->set('pipeline.render.max_queue_wait_seconds', 3_600);
        $video = startedRender();
        $step = renderStep($video, 's001');
        runScene($step);
        $id = (string) (RenderSteps::state($step)['id'] ?? '');
        RenderFakes::fakeService(renders: fn (): mixed => Http::response(RenderFakes::status($id, 'queued')));

        $this->travel(3_000)->seconds();
        runScene($step)->assertReleased(delay: 10);
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Running);

        $this->travel(601)->seconds();
        runScene($step)->assertNotReleased();

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toStartWith('Render da cena s001: o renderer não começou em 60 min');
    });

    it('fails a step that never got a status for longer than both deadlines', function (): void {
        config()->set('pipeline.render.max_wait_seconds', 600);
        config()->set('pipeline.render.max_queue_wait_seconds', 600);
        $video = startedRender();
        $step = renderStep($video, 's001');
        RenderFakes::fakeService(renders: fn (): mixed => Http::response(['error' => ['code' => 'busy', 'message' => 'restarting']], 503));
        runScene($step)->assertReleased(delay: 30);

        $step->forceFill(['started_at' => now()->subSeconds(1_201)])->save();
        runScene($step)->assertNotReleased();

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toContain('o renderer não terminou em 10 min');
    });

    it('attaches «Renderizar de novo» to the previous job the service still runs, instead of a new attempt (M2)', function (): void {
        $video = startedRender();
        $step = renderStep($video, 's003');
        runScene($step);
        $first = (string) (RenderSteps::state($step)['id'] ?? '');
        RenderSteps::fail($step, 'gave up');
        $step->forceFill(['status' => PipelineStepStatus::Pending, 'error' => null])->save();

        runScene($step)->assertReleased(delay: 10);

        $requests = RenderFakes::requests('/renders');
        expect(array_map(fn (Request $request): string => $request->method(), $requests))->toBe(['POST', 'GET'])
            ->and($requests[1]->url())->toEndWith('/renders/'.$first)
            ->and(RenderSteps::state($step)['id'] ?? null)->toBe($first)
            ->and($step->refresh()->attempts)->toBe(2)
            ->and($step->status)->toBe(PipelineStepStatus::Running);
    });

    it('submits a new attempt when the previous job failed in the service', function (): void {
        $video = startedRender();
        $step = renderStep($video, 's003');
        runScene($step);
        RenderSteps::fail($step, 'gave up');
        $step->forceFill(['status' => PipelineStepStatus::Pending, 'error' => null])->save();
        RenderFakes::fakeService(renders: fn (Request $request): mixed => $request->method() === 'GET'
            ? Http::response(RenderFakes::status(basename($request->url()), 'failed', ['error' => 'crash']))
            : Http::response(RenderFakes::status((string) $request['id'], 'queued'), 202));

        runScene($step);

        $posts = array_values(array_filter(RenderFakes::requests('/renders'), fn (Request $request): bool => $request->method() === 'POST'));
        expect($posts)->toHaveCount(2)
            ->and($posts[1]['id'])->toEndWith('-a2');
    });

    it('gives two videos with the same scene inputs two service jobs (M4)', function (): void {
        $video = startedRender();
        $second = RenderFakes::readyVideoOf(Video::query()->findOrFail($video->getKey())->scriptRevision()->firstOrFail());
        renders()->start($second);

        runScene(renderStep($video, 's005'));
        runScene(renderStep($second, 's005'));

        $posts = array_values(array_filter(RenderFakes::requests('/renders'), fn (Request $request): bool => $request->method() === 'POST'));
        expect(app(ScenePlanner::class)->planScene($second, 's005')?->inputHash)->toBe(app(ScenePlanner::class)->planScene($video, 's005')?->inputHash)
            ->and($posts)->toHaveCount(2)
            ->and($posts[0]['id'])->not->toBe($posts[1]['id'])
            ->and($posts[0]['id'])->toContain(str_replace('-', '', (string) renderStep($video, 's005')->getKey()))
            ->and($posts[1]['id'])->toContain(str_replace('-', '', (string) renderStep($second, 's005')->getKey()));
    });

    it('keeps the video\'s own unchanged scene render on «Renderizar de novo» (L1)', function (): void {
        $video = renderedVideo();
        $own = app(RenderAssets::class)->scene($video, 's002');
        $before = count(RenderFakes::requests('/renders'));
        $step = renderStep($video, 's002');
        $step->forceFill(['status' => PipelineStepStatus::Pending])->save();

        runScene($step)->assertNotReleased();

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(count(RenderFakes::requests('/renders')))->toBe($before)
            ->and(Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Render)->where('scene_key', 's002')->pluck('id')->all())
            ->toBe([$own?->getKey()]);
    });

    it('explains the service failure codes in pt_BR (L2)', function (): void {
        $video = startedRender();
        $step = renderStep($video, 's004');
        RenderFakes::fakeService(renders: fn (Request $request): mixed => Http::response(RenderFakes::status((string) ($request['id'] ?? 'x'), 'failed', [
            'error' => 'interrompido: the service restarted',
            'error_code' => 'interrupted',
        ]), 202));

        runScene($step);

        expect($step->refresh()->error)->toBe("Render da cena s004 falhou no renderer: o renderizador reiniciou: use «Renderizar de novo».\nDetalhe do renderer: interrompido: the service restarted");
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

        expect($job->retryUntil()->getTimestamp())->toBeGreaterThan(now()->addSeconds(RenderSteps::maxWaitSeconds() + RenderSteps::maxQueueWaitSeconds())->getTimestamp())
            ->and($job->uniqueFor)->toBeGreaterThan(RenderSteps::retryUntilSeconds())
            ->and((new AssembleVideo('x'))->retryUntil()->getTimestamp())->toBe($job->retryUntil()->getTimestamp())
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
            ->and(array_column($post['scenes'], 'frames'))->toBe([26, 30, 30, 30, 30, 55])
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
                'output' => $output, 'duration_ms' => 6700, 'size_bytes' => 5, 'frames' => 201,
                'narration_ms' => 5700, 'padded_ms' => 1000, 'trimmed_ms' => 0,
                'loudness' => ['integrated' => -14.1, 'true_peak' => -1.6, 'lra' => 5.2],
                'normalization_type' => 'linear',
                'warnings' => [['code' => 'true_peak_over', 'message' => 'true peak -0.9 dBTP above -1']],
                'video' => ['codec' => 'h264', 'profile' => 'High', 'width' => 1920, 'height' => 1080, 'fps' => 30, 'gop' => 15],
            ]), 202);
        });

        runAssembly($step)->assertNotReleased();

        $final = app(RenderAssets::class)->final($video);
        $narration = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Audio)->whereNull('scene_key')->sole();
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($video->refresh()->status)->toBe(VideoStatus::Review)
            ->and($final?->meta)->toMatchArray([
                'kind' => 'final', 'duration_ms' => 6700, 'size_bytes' => 5, 'frames' => 201,
                'narration_ms' => 5700, 'padded_ms' => 1000, 'trimmed_ms' => 0,
                'loudness' => ['integrated' => -14.1, 'true_peak' => -1.6, 'lra' => 5.2],
                'normalization_type' => 'linear',
                'warnings' => [['code' => 'true_peak_over', 'message' => 'true peak -0.9 dBTP above -1']],
                'scene_hashes' => app(ScenePlanner::class)->hashes($video),
                'narration_sha256' => $narration->checksum,
                'hyperframes' => RenderFakes::HYPERFRAMES,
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

    it('refuses to assemble a scene whose inputs changed during the render, submitting nothing (H1)', function (): void {
        $video = renderedVideo();
        $image = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Visual)->where('scene_key', 's005')->sole();
        Storage::disk('local')->put($image->path, 'a new image');
        $image->forceFill(['checksum' => hash('sha256', 'a new image')])->save();

        runAssembly(renderStep($video, null))->assertNotReleased();

        expect(renderStep($video, null)->status)->toBe(PipelineStepStatus::Failed)
            ->and(renderStep($video, null)->error)->toBe('A cena s005 mudou durante o render: use «Renderizar de novo».')
            ->and(RenderFakes::requests('/assemblies'))->toBe([]);
    });

    it('explains a frame mismatch in pt_BR and keeps the service detail (L2)', function (): void {
        $video = renderedVideo();
        RenderFakes::fakeService(assemblies: fn (Request $request): mixed => Http::response(RenderFakes::status((string) $request['id'], 'failed', [
            'error' => 'scene 3 has 29 frames, expected 30', 'error_code' => 'frame_mismatch',
        ]), 202));

        runAssembly(renderStep($video, null));

        expect(renderStep($video, null)->error)->toBe('Montagem do vídeo final falhou no renderer: o número de quadros de uma cena (ou do vídeo montado) não bate com o planejado: use «Renderizar de novo».'
            ."\nDetalhe do renderer: scene 3 has 29 frames, expected 30");
    });

    it('attaches to the previous assembly of the same inputs that the service still runs (M2)', function (): void {
        $video = renderedVideo();
        $step = renderStep($video, null);
        runAssembly($step);
        $first = RenderSteps::state($step);
        RenderSteps::fail($step, 'gave up');
        $step->forceFill(['status' => PipelineStepStatus::Pending, 'error' => null])->save();

        runAssembly($step, '01jsecondsecondsecondsecon')->assertReleased(delay: 10);

        $requests = RenderFakes::requests('/assemblies');
        expect(array_map(fn (Request $request): string => $request->method(), $requests))->toBe(['POST', 'GET'])
            ->and(RenderSteps::state($step)['id'] ?? null)->toBe($first['id'] ?? 'missing')
            ->and(RenderSteps::state($step)['output'] ?? null)->toBe($first['output'] ?? 'missing');
    });
});

/**
 * Runs the assembly of a rendered video with a service that finishes it at once.
 */
function assembledVideo(): Video
{
    $video = renderedVideo();
    RenderFakes::fakeService(assemblies: function (Request $request): mixed {
        $output = (string) $request['output'];
        Storage::disk('local')->put($output, 'FINAL');

        return Http::response(RenderFakes::status((string) $request['id'], 'done', ['output' => $output, 'duration_ms' => 6700, 'frames' => 201]), 202);
    });
    runAssembly(renderStep($video, null));

    return $video->refresh();
}

describe('changed inputs after or during the render (H1)', function (): void {
    it('knows when the final video is out of date, and refuses its upload', function (): void {
        $video = assembledVideo();
        // The upload also needs a chosen thumbnail (decision 99).
        $option = RenderFakes::asset($video, null, AssetType::Thumbnail, null, "thumbnails/{$video->getKey()}/options/x-left.png", 'PNG', ['kind' => 'option', 'layout' => 'left']);
        $video->forceFill(['thumbnail_asset_id' => $option->getKey()])->save();

        expect(renders()->finalIsStale($video))->toBeFalse()
            ->and($video->canUpload())->toBeTrue();

        $image = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Visual)->where('scene_key', 's003')->sole();
        $image->forceFill(['checksum' => hash('sha256', 'other')])->save();

        expect(renders()->finalIsStale($video))->toBeTrue()
            ->and($video->canUpload())->toBeFalse()
            ->and($video->refresh()->status)->toBe(VideoStatus::Review);
    });

    it('sees a new narration as a change, and a final without the facts as out of date', function (): void {
        $video = assembledVideo();
        Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Audio)->whereNull('scene_key')->update(['checksum' => hash('sha256', 'new narration')]);

        expect(renders()->finalIsStale($video))->toBeTrue();

        $other = RenderFakes::readyVideo();
        RenderFakes::asset($other, RenderFakes::doneStep($other, PipelineStepName::Render, null), AssetType::Render, null, "renders/{$other->getKey()}/final/old.mp4", 'old', ['kind' => 'final']);

        expect(renders()->finalIsStale($other))->toBeTrue()
            ->and(renders()->finalIsStale(RenderFakes::readyVideo()))->toBeFalse();
    });

    it('uses the version the final was rendered with when the renderer is down', function (): void {
        $video = assembledVideo();
        RenderFakes::fakeService(hyperframes: null);
        Cache::forget(RenderProduction::HEALTH_CACHE_KEY);

        expect(renders()->finalIsStale($video))->toBeFalse();
    });

    it('refuses to redo audio, images or the track while the render runs', function (): void {
        $video = startedRender();
        $audio = PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Audio)->where('scene_key', 's001')->sole();
        $image = PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Visual)->where('scene_key', 's005')->sole();
        $music = PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Music)->sole();

        $calls = [
            'redo audio' => fn () => app(AudioProduction::class)->redo($audio),
            'redo image' => fn () => app(VisualProduction::class)->redo($image),
            'redo music' => fn () => app(MusicProduction::class)->redo($music),
        ];
        foreach ($calls as $name => $call) {
            try {
                $call();
                $this->fail("No exception for {$name}.");
            } catch (RenderInProgress $exception) {
                expect($exception->getMessage())->toBe('Aguarde o render terminar.');
            }
        }

        foreach ([$audio, $image, $music] as $step) {
            $step->forceFill(['status' => PipelineStepStatus::Failed])->save();
        }
        $retries = [
            'retry audio' => fn () => app(AudioProduction::class)->retry($audio),
            'retry image' => fn () => app(VisualProduction::class)->retry($image),
            'retry music' => fn () => app(MusicProduction::class)->retry($music),
        ];
        foreach ($retries as $name => $call) {
            try {
                $call();
                $this->fail("No exception for {$name}.");
            } catch (RenderInProgress) {
            }
        }

        expect(collect([$audio, $image, $music])->map(fn (PipelineStep $step): PipelineStepStatus => $step->refresh()->status)->unique()->all())
            ->toBe([PipelineStepStatus::Failed]);
        Bus::assertNotDispatched(GenerateSceneAudio::class);
        Bus::assertNotDispatched(GenerateMusic::class);
    });
});

describe('the full narration (H1)', function (): void {
    it('is never rewritten in place: a failed rebuild keeps the previous file, and no temporary file is left', function (): void {
        Event::fake([VideoAudioCompleted::class]);
        $video = RenderFakes::readyVideo();
        $narration = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Audio)->whereNull('scene_key')->sole();
        $narration->delete();
        foreach (Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Audio)->whereNotNull('scene_key')->get() as $scene) {
            Storage::disk('local')->put($scene->path, Wav::fromPcm16Mono(str_repeat("\x01\x00", 4_410)));
        }

        expect(app(NarrationAssembler::class)->completeIfReady($video))->toBeTrue();
        $path = "videos/{$video->getKey()}/narration.wav";
        $built = (string) Storage::disk('local')->get($path);

        // A scene file that is not a WAV of the same format: the rebuild fails before anything is written.
        $s003 = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Audio)->where('scene_key', 's003')->sole();
        Storage::disk('local')->put($s003->path, Wav::fromPcm16Mono(str_repeat("\x01\x00", 4_410), 24_000));
        $s003->forceFill(['checksum' => hash('sha256', 'changed')])->save();

        expect(app(NarrationAssembler::class)->completeIfReady($video))->toBeFalse()
            ->and(Storage::disk('local')->get($path))->toBe($built)
            ->and(app(NarrationAssembler::class)->problem($video))->not->toBeNull()
            ->and(array_values(array_filter(RenderFakes::filesUnder("videos/{$video->getKey()}"), fn (string $file): bool => str_contains($file, '.tmp-'))))->toBe([]);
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

describe('Horizon', function (): void {
    it('runs the render queue with one process in local and production', function (string $environment): void {
        $defaults = config('horizon.defaults.supervisor-render');
        $override = config("horizon.environments.{$environment}.supervisor-render");

        expect($defaults['queue'])->toBe([RenderScene::QUEUE])
            ->and(AssembleVideo::QUEUE)->toBe(RenderScene::QUEUE)
            ->and($defaults['connection'])->toBe('redis')
            ->and($defaults['timeout'])->toBe((new RenderScene('x'))->timeout)
            ->and($defaults['timeout'])->toBeLessThan(config('queue.connections.redis.retry_after'))
            ->and($override['maxProcesses'] ?? $defaults['maxProcesses'])->toBe(1);
    })->with(['local', 'production']);
});
