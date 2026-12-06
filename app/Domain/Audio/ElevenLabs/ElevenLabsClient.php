<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;

/**
 * ElevenLabs HTTP API (decision 61: Laravel HTTP client, no SDK).
 *
 * Reads `config('services.elevenlabs')` when built. Never retries (the job does, using
 * {@see ElevenLabsException::isRetryable()}); never logs the key or the text. The key lives only in a private
 * property: it is never a method argument (so never in a stack trace), and connection errors are rethrown
 * without the original exception attached.
 */
final class ElevenLabsClient
{
    /** Production output format (decision 53). */
    public const string OUTPUT_FORMAT = 'pcm_44100';

    /**
     * PCM rates accepted by {@see synthesize()} (`output_format=pcm_<rate>`). 44 100 needs the Pro plan or above;
     * the lower ones are for the voice spike on the free plan (decision 66).
     *
     * @var list<int>
     */
    public const array SAMPLE_RATES = [16_000, 22_050, 24_000, 44_100];

    private readonly ?string $apiKey;

    private readonly string $baseUrl;

    private readonly int $timeoutSeconds;

    public function __construct(private readonly HttpFactory $http)
    {
        $key = config('services.elevenlabs.key');
        $baseUrl = config('services.elevenlabs.base_url');
        $timeout = config('services.elevenlabs.timeout');

        $this->apiKey = is_string($key) && trim($key) !== '' ? trim($key) : null;
        $this->baseUrl = is_string($baseUrl) && $baseUrl !== '' ? rtrim($baseUrl, '/') : 'https://api.elevenlabs.io';
        $this->timeoutSeconds = is_int($timeout) && $timeout > 0 ? $timeout : 120;
    }

    public function hasApiKey(): bool
    {
        return $this->apiKey !== null;
    }

    /**
     * `output_format` value for a PCM rate, e.g. `pcm_24000`.
     *
     * @throws InvalidArgumentException when the rate is not one of {@see SAMPLE_RATES}
     */
    public static function outputFormat(int $sampleRate): string
    {
        if (! in_array($sampleRate, self::SAMPLE_RATES, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported PCM sample rate %d; use one of %s.', $sampleRate, implode(', ', self::SAMPLE_RATES),
            ));
        }

        return 'pcm_'.$sampleRate;
    }

    /**
     * `POST /v1/text-to-speech/{voice_id}/with-timestamps?output_format=pcm_<rate>`, at `$sampleRate` or, when null,
     * the request's own rate ({@see TtsRequest::$sampleRate}: 44 100 in production, 24 000 for test videos).
     *
     * @throws InvalidArgumentException when the rate is not one of {@see SAMPLE_RATES} (nothing is sent)
     * @throws ElevenLabsException
     */
    public function synthesize(TtsRequest $request, ?int $sampleRate = null): TtsResult
    {
        $sampleRate ??= $request->sampleRate;
        $outputFormat = self::outputFormat($sampleRate);

        $response = $this->send(static fn (PendingRequest $http): Response => $http
            ->withQueryParameters(['output_format' => $outputFormat])
            ->post('/v1/text-to-speech/'.rawurlencode($request->providerVoiceId).'/with-timestamps', $request->body()));

        $data = $response->json();
        $audio = is_array($data) ? ($data['audio_base64'] ?? null) : null;
        $pcm = is_string($audio) && $audio !== '' ? base64_decode($audio, true) : false;

        if ($pcm === false || $pcm === '') {
            throw ElevenLabsServerError::withoutStatus('invalid_response', 'with-timestamps response without valid audio_base64.');
        }

        if (strlen($pcm) % 2 !== 0) {
            throw ElevenLabsServerError::withoutStatus('invalid_response', 'with-timestamps audio is not 16-bit PCM (odd byte count).');
        }

        $requestId = $response->header('request-id');

        return new TtsResult(
            pcm: $pcm,
            alignment: Alignment::fromApi($data['alignment'] ?? null),
            normalizedAlignment: Alignment::fromApi($data['normalized_alignment'] ?? null),
            requestId: $requestId !== '' ? $requestId : null,
            billedCharacters: $request->characterCount(),
            billedCredits: $request->credits,
            durationMs: TtsResult::pcmDurationMs($pcm, $sampleRate),
            sampleRate: $sampleRate,
        );
    }

    /**
     * `GET /v1/user/subscription`.
     *
     * @param  int|null  $timeoutSeconds  HTTP timeout of this call (default: `services.elevenlabs.timeout`). The audio
     *                                    jobs read it inside the quota lock with 10 s, the panel with 5 s.
     *
     * @throws ElevenLabsException
     */
    public function subscription(?int $timeoutSeconds = null): Subscription
    {
        return Subscription::fromApi($this->send(
            static fn (PendingRequest $http): Response => $http->get('/v1/user/subscription'),
            $timeoutSeconds,
        )->json());
    }

    /**
     * `GET /v1/models` (entries without `model_id` are skipped).
     *
     * @return list<ModelInfo>
     *
     * @throws ElevenLabsException
     */
    public function models(): array
    {
        $data = $this->send(static fn (PendingRequest $http): Response => $http->get('/v1/models'))->json();

        if (! is_array($data) || ! array_is_list($data)) {
            throw ElevenLabsServerError::withoutStatus('invalid_response', 'models response is not a list.');
        }

        return array_values(array_filter(array_map(ModelInfo::fromApi(...), $data)));
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     * @param  int|null  $timeoutSeconds  overrides the configured timeout for this call
     *
     * @throws ElevenLabsException
     */
    private function send(#[\SensitiveParameter] callable $call, ?int $timeoutSeconds = null): Response
    {
        if ($this->apiKey === null) {
            throw ElevenLabsAuthFailed::withoutStatus('missing_api_key', 'ELEVENLABS_API_KEY is not set.');
        }

        $http = $this->http
            ->baseUrl($this->baseUrl)
            ->withHeaders(['xi-api-key' => $this->apiKey])
            ->acceptJson()
            ->timeout($timeoutSeconds !== null && $timeoutSeconds > 0 ? $timeoutSeconds : $this->timeoutSeconds);

        try {
            $response = $call($http);
        } catch (ConnectionException) {
            throw ElevenLabsServerError::withoutStatus('connection_failed', 'could not reach the API.');
        }

        if (! $response->successful()) {
            throw ElevenLabsException::fromResponse($response, $this->redact(...));
        }

        return $response;
    }

    /**
     * The API key never appears in a text taken from an API response. Takes the text, never the key, so the key
     * cannot end up in a stack trace argument.
     */
    private function redact(string $text): string
    {
        return $this->apiKey === null ? $text : str_replace($this->apiKey, '[redacted]', $text);
    }
}
