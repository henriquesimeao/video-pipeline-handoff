<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

const SMOKE_ID = 'smoke-20261205200000';

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    Sleep::fake();
    config()->set('services.renderer.url', 'http://renderer:8080');
    config()->set('services.renderer.token', 'renderer-secret-token-0123456789');
    $this->travelTo(CarbonImmutable::parse('2026-12-05 20:00:00', 'UTC'));
});

/**
 * @return array<string, mixed>
 */
function smokeStatus(string $status, array $extra = []): array
{
    return [
        'id' => SMOKE_ID,
        'status' => $status,
        'progress' => $status === 'done' ? 1 : 0.5,
        'output' => 'renders/'.SMOKE_ID.'/smoke.mp4',
        'duration_ms' => $status === 'done' ? 3000 : null,
        'size_bytes' => $status === 'done' ? 1_238_748 : null,
        'error' => null,
        'log_tail' => [],
        ...$extra,
    ];
}

function fakeHealth(): array
{
    return ['ok' => true, 'hyperframes' => '0.10.15', 'ffmpeg' => 'n8.0.1-66-g27b8d1a017-20260228', 'chromium' => 'Chromium 149.0.7827.0'];
}

it('copies the fixture, renders it and prints the result', function (): void {
    Http::fake([
        'http://renderer:8080/health' => Http::response(fakeHealth()),
        'http://renderer:8080/renders' => Http::response(smokeStatus('queued'), 202),
        'http://renderer:8080/renders/'.SMOKE_ID => Http::sequence()
            ->push(smokeStatus('running'))
            ->push(smokeStatus('done')),
    ]);

    $this->artisan('pipeline:render-smoke', ['--title' => 'Teste'])
        ->expectsOutputToContain('hyperframes 0.10.15')
        ->expectsOutputToContain('Render '.SMOKE_ID.' enviado (queued).')
        ->expectsOutputToContain('running 50%')
        ->expectsOutputToContain('done 100%')
        ->expectsOutputToContain('Arquivo: renders/'.SMOKE_ID.'/smoke.mp4')
        ->expectsOutputToContain('Tamanho: 1.238.748 bytes (1.18 MB)')
        ->expectsOutputToContain('Duração: 3.00 s')
        ->expectsOutputToContain('docker compose cp app:')
        ->assertSuccessful();

    Storage::disk('local')->assertExists('renders/'.SMOKE_ID.'/composition/index.html');
    expect(Storage::disk('local')->get('renders/'.SMOKE_ID.'/composition/index.html'))
        ->toBe(file_get_contents(base_path('renderer/fixtures/smoke/index.html')));

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://renderer:8080/renders'
        && $request['id'] === SMOKE_ID
        && $request['composition_dir'] === 'renders/'.SMOKE_ID.'/composition'
        && $request['output'] === 'renders/'.SMOKE_ID.'/smoke.mp4'
        && $request['fps'] === 30
        && $request['quality'] === 'draft'
        && $request['video_bitrate'] === '8M'
        && json_decode($request->body(), true)['variables'] === ['title' => 'Teste']);
    Sleep::assertSleptTimes(2);
});

it('reports a failed render with its log tail', function (): void {
    Http::fake([
        'http://renderer:8080/health' => Http::response(fakeHealth()),
        'http://renderer:8080/renders' => Http::response(smokeStatus('queued'), 202),
        'http://renderer:8080/renders/'.SMOKE_ID => Http::response(smokeStatus('failed', [
            'error' => 'hyperframes render: exit 1 — Error: composition failed to load',
            'log_tail' => ['Error: composition failed to load'],
        ])),
    ]);

    $this->artisan('pipeline:render-smoke')
        ->expectsOutputToContain('falhou: hyperframes render: exit 1')
        ->expectsOutputToContain('  Error: composition failed to load')
        ->assertFailed();
});

it('gives up after the timeout', function (): void {
    Http::fake([
        'http://renderer:8080/health' => Http::response(fakeHealth()),
        'http://renderer:8080/renders' => Http::response(smokeStatus('queued'), 202),
        'http://renderer:8080/renders/'.SMOKE_ID => Http::response(smokeStatus('running')),
    ]);

    $this->artisan('pipeline:render-smoke', ['--timeout' => 5])
        ->expectsOutputToContain('não terminou em 5 s')
        ->assertFailed();

    Sleep::assertSleptTimes(5);
});

it('stops when the renderer is unreachable', function (): void {
    Http::fake(['http://renderer:8080/health' => Http::response(['error' => ['code' => 'internal_error', 'message' => 'down']], 503)]);

    $this->artisan('pipeline:render-smoke')
        ->expectsOutputToContain('Serviço renderer indisponível: Renderer HTTP 503')
        ->assertFailed();

    Storage::disk('local')->assertDirectoryEmpty('/');
});

it('warns and still tries when the health check reports a missing tool (503 with ok false)', function (): void {
    Http::fake([
        'http://renderer:8080/health' => Http::response(['ok' => false, 'hyperframes' => '0.10.15', 'ffmpeg' => null, 'chromium' => 'Chromium 149'], 503),
        'http://renderer:8080/renders' => Http::response(smokeStatus('queued'), 202),
        'http://renderer:8080/renders/'.SMOKE_ID => Http::response(smokeStatus('done')),
    ]);

    $this->artisan('pipeline:render-smoke')
        ->expectsOutputToContain('ffmpeg ?')
        ->expectsOutputToContain('sem todas as versões')
        ->expectsOutputToContain('Render concluído')
        ->assertSuccessful();
});

it('refuses to run without a token', function (): void {
    config()->set('services.renderer.token', null);
    Http::fake();

    $this->artisan('pipeline:render-smoke')
        ->expectsOutputToContain('RENDERER_TOKEN não está configurado')
        ->assertFailed();

    Http::assertNothingSent();
});

it('validates its options', function (array $options, string $message): void {
    Http::fake();

    $this->artisan('pipeline:render-smoke', $options)->expectsOutputToContain($message)->assertFailed();
    Http::assertNothingSent();
})->with([
    'timeout' => [['--timeout' => 'abc'], '--timeout deve ser'],
    'quality' => [['--quality' => 'ultra'], '--quality deve ser'],
]);
