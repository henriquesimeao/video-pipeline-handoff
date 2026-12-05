<?php

declare(strict_types=1);

use App\Domain\Render\RendererAuthFailed;
use App\Domain\Render\RendererClient;
use App\Domain\Render\RendererException;
use App\Domain\Render\RendererInvalidRequest;
use App\Domain\Render\RendererServerError;
use App\Domain\Render\RenderNotFound;
use App\Domain\Render\RenderRequest;
use App\Domain\Render\RenderStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const RENDERER_TEST_TOKEN = 'renderer-secret-token-0123456789';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('services.renderer.url', 'http://renderer:8080');
    config()->set('services.renderer.token', RENDERER_TEST_TOKEN);
});

/**
 * @return array<string, mixed>
 */
function renderStatusBody(string $status = 'queued', array $extra = []): array
{
    return [
        'id' => 'video-1',
        'status' => $status,
        'progress' => 0,
        'output' => 'renders/video-1/video.mp4',
        'duration_ms' => null,
        'size_bytes' => null,
        'error' => null,
        'log_tail' => [],
        'created_at' => '2026-12-05T20:00:00.000Z',
        ...$extra,
    ];
}

it('reads the health without sending the token', function (): void {
    Http::fake(['http://renderer:8080/health' => Http::response(['ok' => true, 'hyperframes' => '0.10.15', 'ffmpeg' => 'n8.0.1', 'chromium' => 'Chromium 149'])]);

    $health = app(RendererClient::class)->health();

    expect($health->ok)->toBeTrue()
        ->and($health->hyperframes)->toBe('0.10.15')
        ->and($health->ffmpeg)->toBe('n8.0.1')
        ->and($health->chromium)->toBe('Chromium 149');
    Http::assertSent(fn (Request $request): bool => ! $request->hasHeader(RendererClient::TOKEN_HEADER));
});

it('submits a render with the token and the request body', function (): void {
    Http::fake(['http://renderer:8080/renders' => Http::response(renderStatusBody(), 202)]);

    $status = app(RendererClient::class)->submit(new RenderRequest(
        id: 'video-1',
        compositionDir: 'renders/video-1/composition',
        output: 'renders/video-1/video.mp4',
        quality: 'delivery',
        videoBitrate: '8M',
        variables: ['title' => 'Olá'],
    ));

    expect($status->status)->toBe(RenderStatus::QUEUED)->and($status->isFinished())->toBeFalse();
    Http::assertSent(function (Request $request): bool {
        return $request->method() === 'POST'
            && $request->header(RendererClient::TOKEN_HEADER) === [RENDERER_TEST_TOKEN]
            && json_decode($request->body(), true) === [
                'id' => 'video-1',
                'composition_dir' => 'renders/video-1/composition',
                'composition' => 'index.html',
                'output' => 'renders/video-1/video.mp4',
                'fps' => 30,
                'quality' => 'delivery',
                'video_bitrate' => '8M',
                'variables' => ['title' => 'Olá'],
            ];
    });
});

it('omits empty variables from the body', function (): void {
    Http::fake(['http://renderer:8080/renders' => Http::response(renderStatusBody(), 202)]);

    app(RendererClient::class)->submit(new RenderRequest('video-1', 'renders/c', 'renders/v.mp4'));

    Http::assertSent(fn (Request $request): bool => ! str_contains($request->body(), 'variables'));
});

it('asks for the delivery quality and leaves workers to the service by default', function (): void {
    Http::fake(['http://renderer:8080/renders' => Http::response(renderStatusBody(), 202)]);

    app(RendererClient::class)->submit(new RenderRequest('video-1', 'renders/c', 'renders/v.mp4'));

    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return $body['quality'] === 'delivery' && ! array_key_exists('workers', $body);
    });
});

it('tells a new job (202) from a known id (200)', function (): void {
    Http::fake(['http://renderer:8080/renders' => Http::sequence()
        ->push(renderStatusBody('queued'), 202)
        ->push(renderStatusBody('done', ['progress' => 1, 'duration_ms' => 3000]), 200)]);
    $client = app(RendererClient::class);
    $request = new RenderRequest('video-1', 'renders/c', 'renders/v.mp4');

    $first = $client->submit($request);
    $again = $client->submit($request);

    expect($first->created)->toBeTrue()
        ->and($first->status)->toBe(RenderStatus::QUEUED)
        ->and($again->created)->toBeFalse()
        ->and($again->isDone())->toBeTrue();
});

it('reads a 503 health with ok false as an unhealthy service, not an error', function (): void {
    Http::fake(['http://renderer:8080/health' => Http::response(['ok' => false, 'hyperframes' => '0.10.15', 'ffmpeg' => 'n8.0.1', 'chromium' => null], 503)]);

    $health = app(RendererClient::class)->health();

    expect($health->ok)->toBeFalse()
        ->and($health->hyperframes)->toBe('0.10.15')
        ->and($health->chromium)->toBeNull();
});

it('treats an HTML 502 from a proxy as a retryable server error without its body', function (): void {
    Http::fake(['http://renderer:8080/renders/video-1' => Http::response('<html><body><h1>502 Bad Gateway</h1></body></html>', 502, ['Content-Type' => 'text/html'])]);

    try {
        app(RendererClient::class)->status('video-1');
        $this->fail('expected an exception');
    } catch (RendererServerError $exception) {
        expect($exception->status)->toBe(502)
            ->and($exception->errorCode)->toBeNull()
            ->and($exception->isRetryable())->toBeTrue()
            ->and($exception->getMessage())->toBe('Renderer HTTP 502');
    }
});

it('never puts the token in the message or the trace of a 5xx or 422', function (int $status, string $class): void {
    Http::fake(['http://renderer:8080/renders' => Http::response(['error' => [
        'code' => 'some_code', 'message' => 'echo '.RENDERER_TEST_TOKEN, 'log_tail' => ['line '.RENDERER_TEST_TOKEN],
    ]], $status)]);

    try {
        app(RendererClient::class)->submit(new RenderRequest('video-1', 'renders/c', 'renders/v.mp4'));
        $this->fail('expected an exception');
    } catch (RendererException $exception) {
        expect($exception)->toBeInstanceOf($class)
            ->and((string) $exception)->not->toContain(RENDERER_TEST_TOKEN)
            ->and($exception->getTraceAsString())->not->toContain(RENDERER_TEST_TOKEN)
            ->and(implode("\n", $exception->logTail))->not->toContain(RENDERER_TEST_TOKEN);
    }
})->with([
    'server error' => [500, RendererServerError::class],
    'invalid request' => [422, RendererInvalidRequest::class],
]);

it('reads a finished status', function (): void {
    Http::fake(['http://renderer:8080/renders/video-1' => Http::response(renderStatusBody('done', [
        'progress' => 1, 'duration_ms' => 3000, 'size_bytes' => 1_238_748, 'log_tail' => ['Render complete'],
    ]))]);

    $status = app(RendererClient::class)->status('video-1');

    expect($status->isDone())->toBeTrue()
        ->and($status->progress)->toBe(1.0)
        ->and($status->durationMs)->toBe(3000)
        ->and($status->sizeBytes)->toBe(1_238_748)
        ->and($status->output)->toBe('renders/video-1/video.mp4')
        ->and($status->logTail)->toBe(['Render complete']);
});

it('takes snapshots and returns the paths', function (): void {
    Http::fake(['http://renderer:8080/snapshots' => Http::response(['paths' => ['thumbs/v1/at-1.5s.png']])]);

    $paths = app(RendererClient::class)->snapshot('renders/v1/thumb', [1.5], 'thumbs/v1', ['title' => 'Capa']);

    expect($paths)->toBe(['thumbs/v1/at-1.5s.png']);
    Http::assertSent(fn (Request $request): bool => json_decode($request->body(), true) === [
        'composition_dir' => 'renders/v1/thumb', 'at' => [1.5], 'output_dir' => 'thumbs/v1', 'variables' => ['title' => 'Capa'],
    ]);
});

it('maps error answers to typed exceptions', function (int $status, string $class, bool $retryable): void {
    Http::fake(['http://renderer:8080/renders/video-1' => Http::response(['error' => ['code' => 'some_code', 'message' => 'service said no']], $status)]);

    try {
        app(RendererClient::class)->status('video-1');
        $this->fail('expected an exception');
    } catch (RendererException $exception) {
        expect($exception)->toBeInstanceOf($class)
            ->and($exception->status)->toBe($status)
            ->and($exception->errorCode)->toBe('some_code')
            ->and($exception->isRetryable())->toBe($retryable)
            ->and($exception->getMessage())->toBe("Renderer HTTP {$status} (some_code): service said no");
    }
})->with([
    'unauthorized' => [401, RendererAuthFailed::class, false],
    'not found' => [404, RenderNotFound::class, false],
    'invalid' => [422, RendererInvalidRequest::class, false],
    'too large' => [413, RendererInvalidRequest::class, false],
    'server' => [500, RendererServerError::class, true],
    'bad gateway' => [502, RendererServerError::class, true],
]);

it('keeps the log tail of a failed snapshot', function (): void {
    Http::fake(['http://renderer:8080/snapshots' => Http::response(['error' => [
        'code' => 'snapshot_failed', 'message' => 'hyperframes snapshot: exit 1', 'log_tail' => ['Error: boom'],
    ]], 500)]);

    expect(fn () => app(RendererClient::class)->snapshot('c', [1], 'out'))
        ->toThrow(function (RendererServerError $exception): void {
            expect($exception->logTail)->toBe(['Error: boom']);
        });
});

it('never puts the token in an exception, even when the service echoes it', function (): void {
    Http::fake(['http://renderer:8080/renders' => Http::response(['error' => ['code' => 'unauthorized', 'message' => 'bad token '.RENDERER_TEST_TOKEN]], 401)]);

    try {
        app(RendererClient::class)->submit(new RenderRequest('video-1', 'renders/c', 'renders/v.mp4'));
        $this->fail('expected an exception');
    } catch (RendererAuthFailed $exception) {
        expect((string) $exception)->not->toContain(RENDERER_TEST_TOKEN)
            ->and($exception->getTraceAsString())->not->toContain(RENDERER_TEST_TOKEN)
            ->and($exception->getMessage())->toContain('[redacted]');
    }
});

it('maps a connection error to a retryable server error without the token', function (): void {
    Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect to renderer port 8080 '.RENDERER_TEST_TOKEN));

    try {
        app(RendererClient::class)->status('video-1');
        $this->fail('expected an exception');
    } catch (RendererServerError $exception) {
        expect($exception->errorCode)->toBe('connection_failed')
            ->and($exception->isRetryable())->toBeTrue()
            ->and((string) $exception)->not->toContain(RENDERER_TEST_TOKEN)
            ->and($exception->getPrevious())->toBeNull();
    }
});

it('refuses to call without a token', function (): void {
    config()->set('services.renderer.token', '');
    Http::fake();

    $client = app(RendererClient::class);

    expect($client->hasToken())->toBeFalse()
        ->and(fn () => $client->status('video-1'))->toThrow(RendererAuthFailed::class, 'RENDERER_TOKEN is not set');
    Http::assertNothingSent();
});

it('rejects an unreadable status answer', function (): void {
    Http::fake(['http://renderer:8080/renders/video-1' => Http::response(['id' => 'video-1', 'status' => 'exploded'])]);

    expect(fn () => app(RendererClient::class)->status('video-1'))->toThrow(RendererServerError::class, 'invalid_response');
});

it('validates requests before sending', function (Closure $build): void {
    Http::fake();

    expect($build)->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with([
    'id with slash' => [fn () => new RenderRequest('../x', 'renders/c', 'renders/v.mp4')],
    'absolute composition dir' => [fn () => new RenderRequest('ok', '/etc', 'renders/v.mp4')],
    'escaping output' => [fn () => new RenderRequest('ok', 'renders/c', 'renders/../../v.mp4')],
    'not mp4' => [fn () => new RenderRequest('ok', 'renders/c', 'renders/v.mov')],
    'fps' => [fn () => new RenderRequest('ok', 'renders/c', 'renders/v.mp4', fps: 0)],
    'quality' => [fn () => new RenderRequest('ok', 'renders/c', 'renders/v.mp4', quality: 'ultra')],
    'workers' => [fn () => new RenderRequest('ok', 'renders/c', 'renders/v.mp4', workers: 25)],
    'snapshot output dir' => [fn () => app(RendererClient::class)->snapshot('c', [1], '../out')],
]);

it('refuses an invalid id for status before sending', function (): void {
    Http::fake();

    expect(fn () => app(RendererClient::class)->status('../../etc'))->toThrow(RendererInvalidRequest::class);
    Http::assertNothingSent();
});
