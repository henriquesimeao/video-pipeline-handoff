<?php

declare(strict_types=1);

namespace App\Domain\Render;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;

/**
 * Client of the internal render service (`renderer/server.mjs`, decision 79), Laravel HTTP client only.
 *
 * Reads `config('services.renderer')` when built. Never retries (callers decide with
 * {@see RendererException::isRetryable()}). The token lives only in a private property: it is never a method
 * argument, never in an exception message, and connection errors are rethrown without the original exception.
 */
final class RendererClient
{
    public const string TOKEN_HEADER = 'X-Renderer-Token';

    private readonly ?string $token;

    private readonly string $baseUrl;

    private readonly int $timeoutSeconds;

    private readonly int $snapshotTimeoutSeconds;

    public function __construct(private readonly HttpFactory $http)
    {
        $token = config('services.renderer.token');
        $url = config('services.renderer.url');
        $timeout = config('services.renderer.timeout');
        $snapshotTimeout = config('services.renderer.snapshot_timeout');

        $this->token = is_string($token) && trim($token) !== '' ? trim($token) : null;
        $this->baseUrl = is_string($url) && $url !== '' ? rtrim($url, '/') : 'http://renderer:8080';
        $this->timeoutSeconds = is_int($timeout) && $timeout > 0 ? $timeout : 30;
        $this->snapshotTimeoutSeconds = is_int($snapshotTimeout) && $snapshotTimeout > 0 ? $snapshotTimeout : 200;
    }

    public function hasToken(): bool
    {
        return $this->token !== null;
    }

    /**
     * `GET /health` (no token needed). The service answers 503 with the same body and `ok: false` when a tool
     * is missing; that is returned as a health with `ok` false, not thrown.
     *
     * @throws RendererException
     */
    public function health(): RendererHealth
    {
        $response = $this->send(static fn (PendingRequest $http): Response => $http->get('/health'), authenticated: false, alsoAccept: [503]);

        if (! $response->successful() && ! is_bool($response->json('ok'))) {
            throw RendererException::fromResponse($response, $this->redact(...));
        }

        return RendererHealth::fromApi($response->json());
    }

    /**
     * `POST /renders`. Returns the job's status: new (`queued`/`running`, `created` true) or, for a known id, its
     * current one (`created` false). A {@see RemotionRenderRequest} renders with the Remotion engine (T16a).
     *
     * @throws RendererException
     */
    public function submit(RenderRequest|RemotionRenderRequest $request): RenderStatus
    {
        $response = $this->send(static fn (PendingRequest $http): Response => $http->post('/renders', $request->toArray()));

        return RenderStatus::fromApi($response->json(), created: $response->status() === 202);
    }

    /**
     * `GET /renders/{id}`.
     *
     * @throws RenderNotFound when the service does not know the id
     * @throws RendererException
     */
    public function status(string $id): RenderStatus
    {
        if (preg_match(RenderRequest::ID_PATTERN, $id) !== 1) {
            throw RendererInvalidRequest::withoutStatus('invalid_id', 'render id must match '.RenderRequest::ID_PATTERN.'.');
        }

        return RenderStatus::fromApi($this->send(static fn (PendingRequest $http): Response => $http->get('/renders/'.rawurlencode($id)))->json());
    }

    /**
     * `POST /assemblies` (T14a/T14e): the final mix and delivery encode. Returns the job's status: new (`created`
     * true, HTTP 202) or, for a known id, its current one (HTTP 200).
     *
     * @throws RendererException
     */
    public function assemble(Assembly $assembly): AssemblyStatus
    {
        $response = $this->send(static fn (PendingRequest $http): Response => $http->post('/assemblies', $assembly->toArray()));

        return AssemblyStatus::fromApi($response->json(), created: $response->status() === 202);
    }

    /**
     * `GET /assemblies/{id}`.
     *
     * @throws RenderNotFound when the service does not know the id
     * @throws RendererException
     */
    public function assemblyStatus(string $id): AssemblyStatus
    {
        if (preg_match(RenderRequest::ID_PATTERN, $id) !== 1) {
            throw RendererInvalidRequest::withoutStatus('invalid_id', 'assembly id must match '.RenderRequest::ID_PATTERN.'.');
        }

        return AssemblyStatus::fromApi($this->send(static fn (PendingRequest $http): Response => $http->get('/assemblies/'.rawurlencode($id)))->json());
    }

    /**
     * `POST /snapshots`: PNG stills at the given times, synchronously. Paths (in, and out: `<outputDir>/at-<s>s.png`)
     * are relative to the `local` disk. Only the composition folder's `index.html` can be captured.
     *
     * @param  list<float|int>  $at  seconds
     * @param  array<string, mixed>  $variables
     * @param  int|null  $timeoutSeconds  HTTP timeout of this call (default `services.renderer.snapshot_timeout`)
     * @return list<string>
     *
     * @throws InvalidArgumentException when a path is not relative (nothing is sent)
     * @throws RendererException
     */
    public function snapshot(string $compositionDir, array $at, string $outputDir, array $variables = [], ?int $timeoutSeconds = null): array
    {
        RenderRequest::assertRelative($compositionDir, 'compositionDir');
        RenderRequest::assertRelative($outputDir, 'outputDir');

        $body = ['composition_dir' => $compositionDir, 'at' => $at, 'output_dir' => $outputDir];
        if ($variables !== []) {
            $body['variables'] = (object) $variables;
        }

        $timeout = $timeoutSeconds !== null && $timeoutSeconds > 0 ? $timeoutSeconds : $this->snapshotTimeoutSeconds;
        $data = $this->send(fn (PendingRequest $http): Response => $http->timeout($timeout)->post('/snapshots', $body))->json();
        $paths = is_array($data) ? ($data['paths'] ?? null) : null;

        if (! is_array($paths) || ! array_is_list($paths) || array_filter($paths, is_string(...)) !== $paths) {
            throw RendererServerError::withoutStatus('invalid_response', 'snapshot answer without a list of paths.');
        }

        /** @var list<string> $paths */
        return $paths;
    }

    /**
     * `POST /probe` (T18b §1): `ffprobe` of a video file on the media volume, synchronously. `$path` is relative to the
     * `local` disk (the service's MEDIA_ROOT). A file without a video stream is a 422 `invalid_media`
     * ({@see RendererInvalidRequest}); a missing file a 404 ({@see RenderNotFound}); every probe slot taken a 503 with
     * `Retry-After` ({@see RendererServerError}, retryable).
     *
     * @throws InvalidArgumentException when the path is not relative (nothing is sent)
     * @throws RendererException
     */
    public function probe(string $path): MediaProbe
    {
        RenderRequest::assertRelative($path, 'path');

        return MediaProbe::fromApi($this->send(static fn (PendingRequest $http): Response => $http->post('/probe', ['path' => $path]))->json());
    }

    /**
     * `POST /lint` (T23b): the shape checks of a `generated_animation` composition and `hyperframes lint`, run
     * synchronously by the service on a staged copy (the folder is not changed). `$compositionDir` is relative to the
     * `local` disk. A page that breaks a shape rule may come back as 200 with `ok` false or as a 422
     * `invalid_composition` ({@see RendererInvalidRequest}, the message names the rule); every slot taken is a 503
     * `busy` with `Retry-After` ({@see RendererServerError}).
     *
     * @throws InvalidArgumentException when the path is not relative (nothing is sent)
     * @throws RendererException
     */
    public function lint(string $compositionDir): LintResult
    {
        RenderRequest::assertRelative($compositionDir, 'compositionDir');

        $body = ['composition_dir' => $compositionDir];

        return LintResult::fromApi($this->send(fn (PendingRequest $http): Response => $http->timeout($this->snapshotTimeoutSeconds)->post('/lint', $body))->json());
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     * @param  list<int>  $alsoAccept  unsuccessful statuses returned to the caller instead of thrown
     *
     * @throws RendererException
     */
    private function send(#[\SensitiveParameter] callable $call, bool $authenticated = true, array $alsoAccept = []): Response
    {
        $http = $this->http
            ->baseUrl($this->baseUrl)
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeoutSeconds);

        if ($authenticated) {
            if ($this->token === null) {
                throw RendererAuthFailed::withoutStatus('missing_token', 'RENDERER_TOKEN is not set.');
            }
            $http = $http->withHeaders([self::TOKEN_HEADER => $this->token]);
        }

        try {
            $response = $call($http);
        } catch (ConnectionException) {
            throw RendererServerError::withoutStatus('connection_failed', 'could not reach the render service at '.$this->baseUrl.'.');
        }

        if (! $response->successful() && ! in_array($response->status(), $alsoAccept, true)) {
            throw RendererException::fromResponse($response, $this->redact(...));
        }

        return $response;
    }

    /**
     * The token never appears in a text taken from a service answer.
     */
    private function redact(string $text): string
    {
        return $this->token === null ? $text : str_replace($this->token, '[redacted]', $text);
    }
}
