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
     * `GET /health` (no token needed).
     *
     * @throws RendererException
     */
    public function health(): RendererHealth
    {
        return RendererHealth::fromApi($this->send(static fn (PendingRequest $http): Response => $http->get('/health'), authenticated: false)->json());
    }

    /**
     * `POST /renders`. Returns the job's status: new (`queued`/`running`) or, for a known id, its current one.
     *
     * @throws RendererException
     */
    public function submit(RenderRequest $request): RenderStatus
    {
        return RenderStatus::fromApi($this->send(static fn (PendingRequest $http): Response => $http->post('/renders', $request->toArray()))->json());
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
     * `POST /snapshots`: PNG stills at the given times, synchronously. Paths (in, and out: `<outputDir>/at-<s>s.png`)
     * are relative to the `local` disk. Only the composition folder's `index.html` can be captured.
     *
     * @param  list<float|int>  $at  seconds
     * @param  array<string, mixed>  $variables
     * @return list<string>
     *
     * @throws InvalidArgumentException when a path is not relative (nothing is sent)
     * @throws RendererException
     */
    public function snapshot(string $compositionDir, array $at, string $outputDir, array $variables = []): array
    {
        RenderRequest::assertRelative($compositionDir, 'compositionDir');
        RenderRequest::assertRelative($outputDir, 'outputDir');

        $body = ['composition_dir' => $compositionDir, 'at' => $at, 'output_dir' => $outputDir];
        if ($variables !== []) {
            $body['variables'] = (object) $variables;
        }

        $data = $this->send(fn (PendingRequest $http): Response => $http->timeout($this->snapshotTimeoutSeconds)->post('/snapshots', $body))->json();
        $paths = is_array($data) ? ($data['paths'] ?? null) : null;

        if (! is_array($paths) || ! array_is_list($paths) || array_filter($paths, is_string(...)) !== $paths) {
            throw RendererServerError::withoutStatus('invalid_response', 'snapshot answer without a list of paths.');
        }

        /** @var list<string> $paths */
        return $paths;
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws RendererException
     */
    private function send(#[\SensitiveParameter] callable $call, bool $authenticated = true): Response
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

        if (! $response->successful()) {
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
