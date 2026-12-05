<?php

declare(strict_types=1);

namespace App\Domain\Music;

use App\Domain\Audio\ElevenLabs\ElevenLabsAuthFailed;
use App\Domain\Audio\ElevenLabs\ElevenLabsClient;
use App\Domain\Audio\ElevenLabs\ElevenLabsException;
use App\Domain\Audio\ElevenLabs\ElevenLabsInvalidRequest;
use App\Domain\Audio\ElevenLabs\ElevenLabsServerError;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;

/**
 * ElevenLabs Music: `POST /v1/music?output_format=<format>` (decisions 74 and 80). Same configuration as
 * {@see ElevenLabsClient} (`config('services.elevenlabs')`: key, base URL, timeout) and the same exceptions
 * ({@see ElevenLabsException::fromResponse()}); model and format from `config('pipeline.music')`.
 *
 * The body always carries `model_id` (the API default is the deprecated `music_v1`) and `force_instrumental: true`.
 * A successful response is the audio file itself, not JSON.
 *
 * Never retries (the job does) and never logs the key or the prompt. The key lives only in a private property, is
 * never a method argument, and connection errors are rethrown without the original exception attached.
 */
final class ElevenLabsMusicClient
{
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
     * @throws ElevenLabsInvalidRequest when the length is out of range or the prompt is empty (nothing is sent)
     * @throws ElevenLabsException
     */
    public function compose(string $prompt, int $lengthMs, ?MusicSettings $settings = null): ComposedMusic
    {
        $settings ??= MusicSettings::fromConfig();

        if ($lengthMs < MusicSettings::MIN_LENGTH_MS || $lengthMs > MusicSettings::MAX_LENGTH_MS) {
            throw ElevenLabsInvalidRequest::withoutStatus('invalid_music_length', sprintf(
                'music_length_ms must be between %d and %d.', MusicSettings::MIN_LENGTH_MS, MusicSettings::MAX_LENGTH_MS,
            ));
        }

        if (trim($prompt) === '') {
            throw ElevenLabsInvalidRequest::withoutStatus('empty_prompt', 'the music prompt is empty.');
        }

        $response = $this->send($settings->outputFormat, [
            'prompt' => $prompt,
            'music_length_ms' => $lengthMs,
            'model_id' => $settings->modelId,
            'force_instrumental' => true,
        ]);

        $bytes = $response->body();
        $contentType = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));

        if ($bytes === '' || $contentType === 'application/json' || str_starts_with($contentType, 'text/')) {
            throw ElevenLabsServerError::withoutStatus('invalid_response', 'music response without audio.');
        }

        $requestId = $response->header('request-id');

        return new ComposedMusic(
            bytes: $bytes,
            mime: $contentType !== '' && $contentType !== 'application/octet-stream' ? $contentType : $settings->mimeType(),
            requestId: $requestId !== '' ? $requestId : null,
        );
    }

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws ElevenLabsException
     */
    private function send(string $outputFormat, #[\SensitiveParameter] array $body): Response
    {
        if ($this->apiKey === null) {
            throw ElevenLabsAuthFailed::withoutStatus('missing_api_key', 'ELEVENLABS_API_KEY is not set.');
        }

        try {
            $response = $this->http
                ->baseUrl($this->baseUrl)
                ->withHeaders(['xi-api-key' => $this->apiKey, 'Accept' => 'audio/*, application/json'])
                ->timeout($this->timeoutSeconds)
                ->withQueryParameters(['output_format' => $outputFormat])
                ->asJson()
                ->post('/v1/music', $body);
        } catch (ConnectionException) {
            throw ElevenLabsServerError::withoutStatus('connection_failed', 'could not reach the API.');
        }

        if (! $response->successful()) {
            throw ElevenLabsException::fromResponse($response, $this->redact(...));
        }

        return $response;
    }

    /**
     * The API key never appears in a text taken from an API response.
     */
    private function redact(string $text): string
    {
        return $this->apiKey === null ? $text : str_replace($this->apiKey, '[redacted]', $text);
    }
}
