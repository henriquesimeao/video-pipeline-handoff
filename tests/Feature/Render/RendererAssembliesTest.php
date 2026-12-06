<?php

declare(strict_types=1);

use App\Domain\Render\Assembly;
use App\Domain\Render\AssemblyStatus;
use App\Domain\Render\HyperFramesRenderer;
use App\Domain\Render\Renderer;
use App\Domain\Render\RendererClient;
use App\Domain\Render\RendererInvalidRequest;
use App\Domain\Render\RendererServerError;
use App\Domain\Render\RenderHandle;
use App\Domain\Render\RenderNotFound;
use App\Domain\Render\SceneComposition;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('services.renderer.url', 'http://renderer:8080');
    config()->set('services.renderer.token', 'renderer-assemblies-token');
});

function assemblyFixture(?string $music = 'music/m.mp3'): Assembly
{
    return new Assembly(
        id: 'final-video-1',
        scenes: [['path' => 'renders/v/scenes/s001/h/scene.mp4', 'frames' => 26], ['path' => 'renders/v/scenes/s002/h/scene.mp4', 'frames' => 30]],
        narration: 'videos/v/narration.wav',
        music: $music,
        output: 'renders/v/final/01j.mp4',
    );
}

it('posts the assembly with scenes and frames, narration, music and output', function (): void {
    Http::fake(['http://renderer:8080/assemblies' => Http::response(['id' => 'final-video-1', 'status' => 'queued', 'progress' => 0], 202)]);

    $status = app(RendererClient::class)->assemble(assemblyFixture());

    expect($status->created)->toBeTrue()
        ->and($status->status)->toBe('queued');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->header(RendererClient::TOKEN_HEADER) === ['renderer-assemblies-token']
        && json_decode($request->body(), true) === [
            'id' => 'final-video-1',
            'scenes' => [['path' => 'renders/v/scenes/s001/h/scene.mp4', 'frames' => 26], ['path' => 'renders/v/scenes/s002/h/scene.mp4', 'frames' => 30]],
            'narration' => 'videos/v/narration.wav',
            'music' => 'music/m.mp3',
            'output' => 'renders/v/final/01j.mp4',
            'fps' => 30,
        ]);
});

it('omits the music when there is no track, and a known id answers 200', function (): void {
    Http::fake(['http://renderer:8080/assemblies' => Http::response(['id' => 'final-video-1', 'status' => 'running'], 200)]);

    $status = app(RendererClient::class)->assemble(assemblyFixture(music: null));

    expect($status->created)->toBeFalse();
    Http::assertSent(fn (Request $request): bool => ! array_key_exists('music', json_decode($request->body(), true)));
});

it('reads a done assembly with loudness, normalisation, warnings and video info', function (): void {
    Http::fake(['http://renderer:8080/assemblies/final-video-1' => Http::response([
        'id' => 'final-video-1', 'kind' => 'assembly', 'status' => 'done', 'progress' => 1,
        'output' => 'renders/v/final/01j.mp4', 'duration_ms' => 1_803_000, 'size_bytes' => 1_812_345_678,
        'loudness' => ['integrated' => -14.0, 'true_peak' => -1.5, 'lra' => 6.2, 'normalization_type' => 'linear'],
        'warnings' => ['loudness off target', ['code' => 'true_peak_over', 'message' => 'true peak above target'], ['code' => 'loudness_unmeasured'], 42],
        'video' => ['codec' => 'h264', 'profile' => 'High', 'width' => 1920, 'height' => 1080, 'fps' => 30, 'gop' => 15, 'extra' => ['x']],
        'frames' => 54_090, 'narration_ms' => 1_802_310, 'padded_ms' => 690, 'trimmed_ms' => 0,
        'started_at' => '2026-12-05T20:00:00.000Z',
        'error' => null, 'log_tail' => ['[mux] done'],
    ])]);

    $status = app(RendererClient::class)->assemblyStatus('final-video-1');

    expect($status->isDone())->toBeTrue()
        ->and($status->durationMs)->toBe(1_803_000)
        ->and($status->sizeBytes)->toBe(1_812_345_678)
        ->and($status->loudness)->toBe(['integrated' => -14.0, 'true_peak' => -1.5, 'lra' => 6.2])
        ->and($status->normalizationType)->toBe('linear')
        ->and($status->warnings)->toBe([
            ['code' => null, 'message' => 'loudness off target'],
            ['code' => 'true_peak_over', 'message' => 'true peak above target'],
            ['code' => 'loudness_unmeasured', 'message' => 'loudness_unmeasured'],
        ])
        ->and($status->frames)->toBe(54_090)
        ->and($status->narrationMs)->toBe(1_802_310)
        ->and($status->paddedMs)->toBe(690)
        ->and($status->trimmedMs)->toBe(0)
        ->and($status->startedAt?->toIso8601ZuluString())->toBe('2026-12-05T20:00:00Z')
        ->and($status->errorCode)->toBeNull()
        ->and($status->video)->toBe(['codec' => 'h264', 'profile' => 'High', 'width' => 1920, 'height' => 1080, 'fps' => 30, 'gop' => 15])
        ->and($status->logTail)->toBe(['[mux] done']);
});

it('reads the error code of a failed assembly and of a failed render', function (): void {
    Http::fake([
        'http://renderer:8080/assemblies/final-video-2' => Http::response([
            'id' => 'final-video-2', 'status' => 'failed', 'error' => 'interrompido', 'error_code' => 'interrupted', 'log_tail' => [],
        ]),
        'http://renderer:8080/renders/scene-x' => Http::response([
            'id' => 'scene-x', 'status' => 'failed', 'error' => 'boom', 'error_code' => 'Not A Code!', 'started_at' => 'garbage', 'log_tail' => [],
        ]),
    ]);

    $assembly = app(RendererClient::class)->assemblyStatus('final-video-2');
    $render = app(RendererClient::class)->status('scene-x');

    expect($assembly->errorCode)->toBe('interrupted')
        ->and($assembly->startedAt)->toBeNull()
        ->and($render->errorCode)->toBeNull()
        ->and($render->startedAt)->toBeNull();
});

it('maps 404 and bad answers, and refuses a bad id before sending', function (): void {
    Http::fake([
        'http://renderer:8080/assemblies/unknown' => Http::response(['error' => ['code' => 'not_found', 'message' => 'unknown id']], 404),
        'http://renderer:8080/assemblies/broken' => Http::response(['status' => 'weird']),
    ]);

    expect(fn () => app(RendererClient::class)->assemblyStatus('unknown'))->toThrow(RenderNotFound::class)
        ->and(fn () => app(RendererClient::class)->assemblyStatus('broken'))->toThrow(RendererServerError::class)
        ->and(fn () => app(RendererClient::class)->assemblyStatus('../x'))->toThrow(RendererInvalidRequest::class);
});

it('refuses an assembly without scenes or with paths outside the disk', function (array $scenes, string $output): void {
    new Assembly('final-1', $scenes, 'videos/v/narration.wav', null, $output);
})->with([
    'no scenes' => [[], 'renders/v/final/a.mp4'],
    'zero frames' => [[['path' => 'renders/a.mp4', 'frames' => 0]], 'renders/v/final/a.mp4'],
    'escaping scene' => [[['path' => '../a.mp4', 'frames' => 3]], 'renders/v/final/a.mp4'],
    'not mp4' => [[['path' => 'renders/a.mp4', 'frames' => 3]], 'renders/v/final/a.mov'],
])->throws(InvalidArgumentException::class);

it('renders a scene through the HyperFrames adapter at the intermediate quality', function (): void {
    Http::fake([
        'http://renderer:8080/renders' => Http::response(['id' => 'scene-abc', 'status' => 'queued'], 202),
        'http://renderer:8080/renders/scene-abc' => Http::response(['id' => 'scene-abc', 'status' => 'running', 'progress' => 0.5]),
    ]);
    $renderer = app(Renderer::class);

    $handle = $renderer->renderScene(new SceneComposition('scene-abc', 'renders/v/scenes/s001/h/composition', 'renders/v/scenes/s001/h/scene.mp4', 30, 26, ['duration_s' => 0.866667]));

    expect($renderer)->toBeInstanceOf(HyperFramesRenderer::class)
        ->and($handle->id)->toBe('scene-abc')
        ->and($handle->kind)->toBe(RenderHandle::SCENE)
        ->and($handle->status?->status)->toBe('queued')
        ->and($renderer->sceneStatus($handle)->progress)->toBe(0.5);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request['quality'] === 'high' && $request['video_bitrate'] === '20M' && $request['fps'] === 30
        && $request['composition'] === 'index.html');
});

it('assembles through the HyperFrames adapter', function (): void {
    Http::fake([
        'http://renderer:8080/assemblies' => Http::response(['id' => 'final-video-1', 'status' => 'queued'], 202),
        'http://renderer:8080/assemblies/final-video-1' => Http::response(['id' => 'final-video-1', 'status' => 'failed', 'error' => 'frame_mismatch']),
    ]);
    $renderer = app(Renderer::class);

    $handle = $renderer->assemble(assemblyFixture());
    $status = $renderer->assemblyStatus($handle);

    expect($handle->status)->toBeInstanceOf(AssemblyStatus::class)
        ->and($status->isFailed())->toBeTrue()
        ->and($status->error)->toBe('frame_mismatch');
});
