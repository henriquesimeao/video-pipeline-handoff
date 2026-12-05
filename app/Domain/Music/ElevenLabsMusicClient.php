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
 * A successful response is the audio file itself, not JSON. It is accepted only when it looks like real audio: at
 * least {@see self::MIN_AUDIO_BYTES} bytes and, for MP3 formats, starting with an `ID3` tag or an MPEG frame sync
 * (`\xFF` followed by a byte ≥ `\xE0`); anything else throws {@see InvalidMusicResponse} (not retryable).
 *
 * The HTTP timeout is `pipeline.music.timeout` ({@see MusicSettings::$timeoutSeconds}, default 300 s), not the
 * speech timeout: composing a track takes longer.
 *
 * Never retries (the job does) and never logs the key or the prompt. The key lives only in a private property, is
 * never a method argument, and connection errors are rethrown without the original exception attached.
 */
final class ElevenLabsMusicClient
{
    /** Smallest body taken as a track (a 3 s MP3 at 192 kbps is about 72 KB). */
    public const int MIN_AUDIO_BYTES = 10_240;

    private readonly ?string $apiKey;

    private readonly string $baseUrl;

    public function __construct(private readonly HttpFactory $http)
    {
        $key = config('services.elevenlabs.key');
        $baseUrl = config('services.elevenlabs.base_url');

        $this->apiKey = is_string($key) && trim($key) !== '' ? trim($key) : null;
        $this->baseUrl = is_string($baseUrl) && $baseUrl !== '' ? rtrim($baseUrl, '/') : 'https://api.elevenlabs.io';
    }

    public function hasApiKey(): bool
    {
        return $this->apiKey !== null;
    }

    /**
     * @throws ElevenLabsInvalidRequest when the length is out of range or the prompt is empty (nothing is sent)
     * @throws InvalidMusicResponse when the 200 response is not usable audio (the call may have been billed)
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

        $response = $this->send($settings, [
            'prompt' => $prompt,
            'music_length_ms' => $lengthMs,
            'model_id' => $settings->modelId,
            'force_instrumental' => true,
        ]);

        $bytes = $response->body();
        $contentType = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));
        $requestId = $response->header('request-id');
        $requestId = $requestId !== '' ? $requestId : null;

        self::assertAudio($bytes, $contentType, $settings, $requestId);

        return new ComposedMusic(
            bytes: $bytes,
            mime: $contentType !== '' && $contentType !== 'application/octet-stream' ? $contentType : $settings->mimeType(),
            requestId: $requestId,
        );
    }

    /**
     * @throws InvalidMusicResponse
     */
    private static function assertAudio(string $bytes, string $contentType, MusicSettings $settings, ?string $requestId): void
    {
        if ($contentType === 'application/json' || str_starts_with($contentType, 'text/')) {
            throw InvalidMusicResponse::because("music response is {$contentType}, not audio.", $requestId);
        }

        if (strlen($bytes) < self::MIN_AUDIO_BYTES) {
            throw InvalidMusicResponse::because(sprintf(
                'music response has %d bytes (at least %d expected).', strlen($bytes), self::MIN_AUDIO_BYTES,
            ), $requestId);
        }

        if ($settings->extension() === 'mp3' && preg_match('/^(?:ID3|\xFF[\xE0-\xFF])/', $bytes) !== 1) {
            throw InvalidMusicResponse::because('music response does not start with an MP3 signature.', $requestId);
        }
    }

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws ElevenLabsException
     */
    private function send(MusicSettings $settings, #[\SensitiveParameter] array $body): Response
    {
        if ($this->apiKey === null) {
            throw ElevenLabsAuthFailed::withoutStatus('missing_api_key', 'ELEVENLABS_API_KEY is not set.');
        }

        try {
            $response = $this->http
                ->baseUrl($this->baseUrl)
                ->withHeaders(['xi-api-key' => $this->apiKey, 'Accept' => 'audio/*, application/json'])
                ->timeout($settings->timeoutSeconds)
                ->withQueryParameters(['output_format' => $settings->outputFormat])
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
