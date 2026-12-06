<?php

declare(strict_types=1);

use App\Domain\Render\RendererClient;
use App\Domain\Render\RendererHealthCheck;
use App\Domain\Render\RendererServerError;
use App\Domain\Render\RenderProduction;
use App\Domain\Render\RenderSteps;
use App\Domain\Render\ScenePlanException;
use App\Domain\Render\ScenePlanner;
use App\Domain\Render\SceneRenderRunner;
use App\Domain\Visuals\CharacterClipChooser;
use App\Domain\Visuals\CharacterPromptBuilder;
use App\Domain\Visuals\CharacterScene;
use App\Domain\Visuals\CharacterVisuals;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\Renderer as RendererName;
use App\Jobs\Render\RenderScene;
use App\Models\Asset;
use App\Models\Channel;
use App\Models\Character;
use App\Models\CharacterClip;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ClipFakes;
use Tests\Support\RenderFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    RenderFakes::configure();
    RenderFakes::fakeService();
    Cache::forget(RendererHealthCheck::CACHE_KEY);
});

afterEach(function (): void {
    if (isset($this->templates)) {
        RenderFakes::removeTemplates($this->templates);
    }
});

/**
 * The fixture templates plus a minimal `character_clip` (the real one lives in the renderer image).
 */
function t18hTemplates(): string
{
    $templates = RenderFakes::templates();
    File::ensureDirectoryExists("{$templates}/character_clip/landscape");
    file_put_contents("{$templates}/character_clip/landscape/index.html", <<<'HTML'
        <!doctype html>
        <html data-composition-variables='[{"id":"clip","type":"string"},{"id":"clip_frames","type":"number"},{"id":"clip_fps","type":"number"}]'>
        <body><div data-composition-id="character_clip" data-width="1920" data-height="1080" data-duration="1"></div></body>
        </html>
        HTML);

    return $templates;
}

/**
 * The ready example video whose scene s006 resolved to a bank clip of `$frames` frames at `$fps`.
 */
function t18hVideo(int $frames = 48, float $fps = 24.0): Video
{
    $video = RenderFakes::readyVideo();
    $clip = ClipFakes::clip(Character::factory()->reference()->create(), ['E2'], 2_000);
    $step = RenderFakes::doneStep($video, PipelineStepName::Visual, 's006');
    RenderFakes::asset($video, $step, AssetType::Visual, 's006', $clip->path, (string) Storage::disk('local')->get($clip->path), [
        'kind' => 'clip', 'clip_id' => $clip->getKey(), 'frames' => $frames, 'fps' => $fps, 'duration_ms' => 2_000,
    ]);

    return $video;
}

function t18hStarted(Video $video): Video
{
    Bus::fake();
    app(RenderProduction::class)->start($video);

    return $video->refresh();
}

function t18hStep(Video $video, string $sceneKey): PipelineStep
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Render)->where('scene_key', $sceneKey)->sole();
}

function t18hRun(PipelineStep $step): RenderScene
{
    $job = (new RenderScene((string) $step->getKey()))->withFakeQueueInteractions();
    $job->handle(app(SceneRenderRunner::class), app(RenderProduction::class));

    return $job;
}

/**
 * @param  array<string, array{int, list<string>}>  $scenes  scene id → [index, codes]
 * @return list<CharacterScene>
 */
function t18hScenes(array $scenes): array
{
    $character = Character::factory()->reference()->make(['name' => 'X']);
    $channel = Channel::factory()->make();
    $channel->forceFill(['id' => '019af3c2-7b1c-7d2e-8f3a-5c6d7e8f9a0b']);
    $list = [];

    foreach ($scenes as $sceneId => [$index, $codes]) {
        $scene = CharacterPromptBuilder::for(['scene_id' => $sceneId, 'visual' => ['type' => 'character']], $index, $character, $channel);
        $list[] = new CharacterScene($sceneId, $index, $codes, $scene->prompt);
    }

    return $list;
}

function t18hClipRow(string $id, int $frames, string $fps, int $durationMs): CharacterClip
{
    $clip = CharacterClip::factory()->make(['id' => $id, 'frames' => $frames, 'fps' => $fps, 'duration_ms' => $durationMs, 'sha256' => hash('sha256', $id)]);
    $clip->forceFill(['id' => $id]);

    return $clip;
}

describe('clip_fit in the scene hash (T18h)', function (): void {
    it('is read from /health, validated as a sha256 and kept out of ok', function (): void {
        RenderFakes::fakeService(clipFit: 'not-a-sha');
        expect(app(RendererClient::class)->health()->clipFit)->toBeNull();

        RenderFakes::fakeService(clipFit: RenderFakes::CLIP_FIT);
        $health = app(RendererClient::class)->health();
        expect($health->clipFit)->toBe(RenderFakes::CLIP_FIT)
            ->and($health->ok)->toBeTrue();

        // An image without clip_fit is still a working renderer for everything else.
        RenderFakes::fakeService(clipFit: null);
        Cache::forget(RendererHealthCheck::CACHE_KEY);
        $check = app(RendererHealthCheck::class);
        expect($check->current()['ok'])->toBeTrue()
            ->and($check->current()['problem'])->toBeNull()
            ->and($check->clipFit())->toBeNull()
            ->and($check->engineProblem(RendererName::HyperFrames))->toBeNull();
    });

    it('changes the hash of a character_clip scene with clip_fit and no other scene', function (): void {
        $this->templates = t18hTemplates();
        $video = t18hVideo();
        $planner = app(ScenePlanner::class);

        $before = collect($planner->plan($video))->keyBy('sceneId');

        RenderFakes::fakeService(clipFit: str_repeat('a', 64));
        Cache::forget(RendererHealthCheck::CACHE_KEY);
        $after = collect($planner->plan($video))->keyBy('sceneId');

        expect($before['s006']->template)->toBe('character_clip')
            ->and($after['s006']->inputHash)->not->toBe($before['s006']->inputHash)
            ->and($planner->planScene($video, 's006')?->inputHash)->toBe($after['s006']->inputHash);

        foreach (['s001', 's002', 's003', 's004', 's005'] as $sceneId) {
            expect($after[$sceneId]->inputHash)->toBe($before[$sceneId]->inputHash);
        }
    });

    it('keeps the same hash while clip_fit does not change', function (): void {
        $this->templates = t18hTemplates();
        $video = t18hVideo();

        $first = app(ScenePlanner::class)->planScene($video, 's006')?->inputHash;
        Cache::forget(RendererHealthCheck::CACHE_KEY);

        expect(app(ScenePlanner::class)->planScene($video, 's006')?->inputHash)->toBe($first);
    });

    it('blocks the planning of clip scenes without clip_fit and nothing else', function (): void {
        $this->templates = t18hTemplates();
        $video = t18hVideo();
        RenderFakes::fakeService(clipFit: null);
        Cache::forget(RendererHealthCheck::CACHE_KEY);
        $planner = app(ScenePlanner::class);

        try {
            $planner->plan($video);
            $this->fail('A clip scene was planned without clip_fit.');
        } catch (ScenePlanException $exception) {
            expect($exception->getMessage())->toContain('clip_fit')->toContain('s006')
                ->and($exception->retryable)->toBeTrue();
        }

        // Other templates are not affected: scene s002 plans, and a video without clip scenes plans whole.
        expect($planner->planScene($video, 's002')?->template)->toBe('timeline')
            ->and(collect($planner->plan(RenderFakes::readyVideo()))->pluck('sceneId')->all())->toContain('s001', 's006');
    });
});

describe('clip variables on the wire (T18h)', function (): void {
    it('sends clip_frames as a JSON integer and clip_fps as a JSON number', function (int $frames, float $fps, string $rawFps): void {
        $this->templates = t18hTemplates();
        $video = t18hStarted(t18hVideo($frames, $fps));

        t18hRun(t18hStep($video, 's006'));

        $posts = array_values(array_filter(RenderFakes::requests('/renders'), fn (Request $request): bool => $request->method() === 'POST'));
        $body = $posts[0]->body();
        $variables = json_decode($body, true)['variables'];

        // A JSON number: `24` or `29.97` (PHP writes an integral float without «.0»); never a string.
        expect($posts)->toHaveCount(1)
            ->and($variables['clip'])->toBe('media/clip.mp4')
            ->and($variables['clip_frames'])->toBeInt()->toBe($frames)
            ->and(is_int($variables['clip_fps']) || is_float($variables['clip_fps']))->toBeTrue()
            ->and($variables['clip_fps'])->toEqual($fps)
            ->and($body)->toContain('"clip_frames":'.$frames)
            ->and($body)->toContain('"clip_fps":'.$rawFps);
    })->with([
        'integral rate' => [48, 24.0, '24'],
        'ntsc rate' => [90, 29.97, '29.97'],
    ]);
});

describe('503 busy at submit (T18h)', function (): void {
    /**
     * @param  array<string, string>  $headers
     */
    function t18hBusy(array $headers): void
    {
        RenderFakes::fakeService(renders: fn (Request $request): mixed => $request->method() === 'POST'
            ? Http::response(['error' => ['code' => 'busy', 'message' => 'all probe slots taken']], 503, $headers)
            : Http::response(RenderFakes::status(basename($request->url()), 'running')));
    }

    it('releases the job after the Retry-After, keeps the step running and submits later', function (): void {
        $this->templates = t18hTemplates();
        $video = t18hStarted(t18hVideo());
        $step = t18hStep($video, 's006');

        t18hBusy(['Retry-After' => '2']);
        t18hRun($step)->assertReleased(delay: 2);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Running)
            ->and($step->error)->toBeNull()
            ->and(RenderSteps::state($step))->toBeNull();

        RenderFakes::fakeService();
        t18hRun($step)->assertReleased(delay: 10);

        $posts = array_values(array_filter(RenderFakes::requests('/renders'), fn (Request $request): bool => $request->method() === 'POST'));
        expect($posts)->toHaveCount(2)
            ->and($posts[0]['id'])->toBe($posts[1]['id'])
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Running)
            ->and(RenderSteps::state($step))->not->toBeNull();
    });

    it('caps the wait at the generic error wait and floors it at one second', function (): void {
        $this->templates = t18hTemplates();
        $video = t18hStarted(t18hVideo());

        t18hBusy(['Retry-After' => '900']);
        t18hRun(t18hStep($video, 's006'))->assertReleased(delay: RenderSteps::ERROR_POLL_SECONDS);

        t18hBusy(['Retry-After' => '0']);
        t18hRun(t18hStep($video, 's006'))->assertReleased(delay: 1);

        expect(RenderSteps::busySeconds(5))->toBe(5);
    });

    it('still gives up past both deadlines', function (): void {
        config()->set('pipeline.render.max_wait_seconds', 600);
        config()->set('pipeline.render.max_queue_wait_seconds', 600);
        $this->templates = t18hTemplates();
        $video = t18hStarted(t18hVideo());
        $step = t18hStep($video, 's006');

        t18hBusy(['Retry-After' => '1']);
        t18hRun($step)->assertReleased(delay: 1);

        $step->forceFill(['started_at' => now()->subSeconds(1_201)])->save();
        t18hRun($step)->assertNotReleased();

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toContain('o renderer não terminou em 10 min');
    });

    it('classifies only 503 with the busy code as busy', function (): void {
        $busy = new RendererServerError('x', 503, 'busy', [], 3);

        expect($busy->isBusy())->toBeTrue()
            ->and((new RendererServerError('x', 503, 'engine_unavailable'))->isBusy())->toBeFalse()
            ->and((new RendererServerError('x', 500, 'busy'))->isBusy())->toBeFalse()
            ->and(RendererServerError::withoutStatus('busy', 'x')->isBusy())->toBeFalse();
    });
});

describe('the 1.25× rule runs on frames / fps (T18h)', function (): void {
    it('uses the playing length, not the container duration', function (): void {
        $scene = t18hScenes(['s001' => [0, []]])[0];

        // 192 frames at 24 fps play for 8 s; the container says 10 s (an audio tail): still short for a 10.001 s slot.
        $tail = t18hClipRow('a', 192, '24.000', 10_000);
        expect(CharacterClipChooser::matches($scene, 10_000, $tail))->toBeTrue()
            ->and(CharacterClipChooser::matches($scene, 10_001, $tail))->toBeFalse();

        // The container duration is shorter than the playing length: the clip covers more than duration_ms says.
        $short = t18hClipRow('b', 240, '24.000', 5_000);
        expect(CharacterClipChooser::matches($scene, 12_500, $short))->toBeTrue()
            ->and(CharacterClipChooser::matches($scene, 12_501, $short))->toBeFalse();
    });

    it('has the exact boundary at fractional rates', function (): void {
        $scene = t18hScenes(['s001' => [0, []]])[0];
        // 90 frames at 29.97 fps = 3003.003 ms; × 1.25 = 3753.75 ms.
        $clip = t18hClipRow('a', 90, '29.970', 3_003);

        expect(CharacterClipChooser::matches($scene, 3_753, $clip))->toBeTrue()
            ->and(CharacterClipChooser::matches($scene, 3_754, $clip))->toBeFalse()
            ->and(CharacterClipChooser::coversSlot(90, 29.97, 3_753))->toBeTrue()
            ->and(CharacterClipChooser::coversSlot(90, 29.97, 3_754))->toBeFalse();
    });

    it('refuses clips with no frames or no rate', function (): void {
        expect(CharacterClipChooser::coversSlot(0, 24.0, 1_000))->toBeFalse()
            ->and(CharacterClipChooser::coversSlot(48, 0.0, 1_000))->toBeFalse()
            ->and(t18hClipRow('a', 48, '24.000', 2_000)->playbackMs())->toBe(2_000.0)
            ->and(t18hClipRow('b', 0, '24.000', 2_000)->playbackMs())->toBe(0.0);
    });

    it('chooses by playing length and orders the candidates by it', function (): void {
        $scenes = t18hScenes(['s001' => [0, []]]);
        // `long` says 3 s but plays 4 s; `short` says 4 s but plays 3 s: the shortest playing clip that covers 2.4 s wins.
        $long = t18hClipRow('b-long', 96, '24.000', 3_000);
        $short = t18hClipRow('a-short', 72, '24.000', 4_000);

        $choices = CharacterClipChooser::choose('ch', $scenes, ['s001' => 2_400], [$long, $short], []);

        expect($choices['s001']->clip?->getKey())->toBe('a-short');
        // Slot 3.8 s: the clip that plays 3 s only covers 3.75 s, so the one that plays 4 s is the only candidate.
        expect(CharacterClipChooser::choose('ch', $scenes, ['s001' => 3_800], [$long, $short], [])['s001']->clip?->getKey())->toBe('b-long');
    });

    it('warns about a manual clip with the same rule and its playing length', function (): void {
        $asset = static fn (array $meta): Asset => new Asset([
            'type' => AssetType::Visual,
            'meta' => ['kind' => 'clip', 'manual' => true, 'slot_ms' => 10_000, ...$meta],
        ]);

        // Container 10 s but 192 frames at 24 fps (8 s): exactly covers 10 s at 1.25×.
        expect(CharacterVisuals::manualClipWarning($asset(['frames' => 192, 'fps' => 24.0, 'duration_ms' => 10_000])))->toBeNull()
            // 191 frames play for 7.958 s: too short, even though duration_ms says 10 s.
            ->and(CharacterVisuals::manualClipWarning($asset(['frames' => 191, 'fps' => 24.0, 'duration_ms' => 10_000])))->toContain('(8,0 s)')->toContain('câmera lenta')
            // Assets written before frames/fps were stored keep the old rule on duration_ms.
            ->and(CharacterVisuals::manualClipWarning($asset(['duration_ms' => 7_999])))->toContain('câmera lenta')
            ->and(CharacterVisuals::manualClipWarning($asset(['duration_ms' => 8_000])))->toBeNull();
    });
});
