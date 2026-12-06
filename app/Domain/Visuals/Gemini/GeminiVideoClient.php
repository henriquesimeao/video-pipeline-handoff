<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini;

use App\Domain\Visuals\Gemini\Video\GeminiVideoBlocked;
use App\Domain\Visuals\Gemini\Video\GeminiVideoTimedOut;
use App\Domain\Visuals\Gemini\Video\GeneratedVideo;
use App\Domain\Visuals\Gemini\Video\ReferenceImage;
use App\Domain\Visuals\Gemini\Video\VideoUsage;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Gemini Omni Flash video clips (decision 104; Laravel HTTP client, no SDK): `POST /v1beta/interactions` with
 * headers `x-goog-api-key` and `Api-Revision`, like {@see GeminiImageClient} and with the same error model
 * ({@see GeminiException}: rate limited / server error retryable; auth, invalid request, refusal not).
 *
 * Request: `input` = the reference images as inline image parts (at most {@see MAX_REFERENCE_IMAGES}, in the
 * given order) followed by the text prompt; `response_format` = `{type: video, duration: "<N>s", resolution,
 * aspect_ratio}`. Two deliveries:
 * - `inline` (default): the video comes base64 in the answer; `store: false` (nothing kept on Google's side);
 * - `uri`: `response_format.delivery = "uri"` for clips above ~4 MB. The docs say service-hosted URI delivery needs
 *   `store: true`, so this mode sends it. The client polls `GET /v1beta/files/{id}` every
 *   `pipeline.character.omni_poll_seconds` until `ACTIVE` (at most `omni_timeout_seconds`, then
 *   {@see GeminiVideoTimedOut}), then downloads `GET /v1beta/files/{id}:download?alt=media`. Only the file id is
 *   taken from the answer's URI: the key is sent to the configured base URL only, never to a host named in a
 *   response.
 *
 * The answer is parsed defensively: the REST shape `steps[model_output].content[{type: video, data|uri,
 * mime_type}]` and the SDK convenience `output_video`. No video but some text → {@see GeminiVideoBlocked}; a 2xx
 * that cannot be used → {@see GeminiInvalidResponse} (not retried: a new call pays for a new clip). `usage` is
 * parsed into a {@see VideoUsage} (the estimate when absent) and its shape is logged.
 *
 * The key lives only in a private property: never a method argument, never in a message or log; connection errors
 * are rethrown without the original exception. The generation call's HTTP timeout is `omni_timeout_seconds`;
 * hitting it raises {@see GeminiVideoTimedOut} (the clip may have been billed).
 */
final class GeminiVideoClient
{
    public const string DEFAULT_MODEL = 'gemini-omni-1.2-flash';

    /** @var list<string> */
    public const array RESOLUTIONS = ['360p', '720p', '1080p'];

    /** @var list<string> */
    public const array ASPECT_RATIOS = ['16:9', '9:16'];

    public const int MIN_DURATION_SECONDS = 3;

    public const int MAX_DURATION_SECONDS = 15;

    public const int MAX_REFERENCE_IMAGES = 6;

    public const string DELIVERY_INLINE = 'inline';

    public const string DELIVERY_URI = 'uri';

    /** @var list<string> */
    public const array DELIVERIES = [self::DELIVERY_INLINE, self::DELIVERY_URI];

    /** Largest request body sent (inline reference images included). */
    public const int MAX_REQUEST_BYTES = 20 * 1024 * 1024;

    /** Largest video accepted (decoded or downloaded). */
    public const int MAX_VIDEO_BYTES = 48 * 1024 * 1024;

    /** Largest interaction answer accepted (an inline video of {@see MAX_VIDEO_BYTES} in base64, plus the rest). */
    public const int MAX_RESPONSE_BYTES = 72 * 1024 * 1024;

    private const string FILE_ID_PATTERN = '/(?:^|\/)files\/([A-Za-z0-9][A-Za-z0-9_-]{0,127})(?=$|[:\/?#])/';

    private readonly ?string $apiKey;

    private readonly string $baseUrl;

    private readonly string $apiRevision;

    public readonly string $model;

    public readonly int $timeoutSeconds;

    public readonly int $pollSeconds;

    public function __construct(private readonly HttpFactory $http)
    {
        $key = config('services.gemini.key');
        $baseUrl = config('services.gemini.base_url');
        $revision = config('services.gemini.api_revision');
        $model = config('pipeline.character.omni_model');
        $timeout = config('pipeline.character.omni_timeout_seconds');
        $poll = config('pipeline.character.omni_poll_seconds');

        $this->apiKey = is_string($key) && trim($key) !== '' ? trim($key) : null;
        $this->baseUrl = is_string($baseUrl) && $baseUrl !== '' ? rtrim($baseUrl, '/') : 'https://generativelanguage.googleapis.com';
        $this->apiRevision = is_string($revision) && $revision !== '' ? $revision : '2026-05-20';
        $this->model = is_string($model) && trim($model) !== '' ? trim($model) : self::DEFAULT_MODEL;
        $this->timeoutSeconds = is_int($timeout) && $timeout > 0 ? $timeout : 600;
        $this->pollSeconds = is_int($poll) && $poll > 0 ? $poll : 5;
    }

    public function hasApiKey(): bool
    {
        return $this->apiKey !== null;
    }

    /**
     * Generates one clip.
     *
     * @param  list<ReferenceImage>  $references  sent in this order, before the prompt
     * @param  int  $durationSeconds  3–15
     * @param  string  $resolution  `360p`, `720p` or `1080p`
     * @param  string  $aspectRatio  `16:9` or `9:16`
     * @param  string|null  $model  null = `config('pipeline.character.omni_model')`
     * @param  string  $delivery  `inline` (store false) or `uri` (store true, polled and downloaded)
     *
     * @throws GeminiException (invalid parameters are refused before calling)
     */
    public function generate(
        string $prompt,
        array $references = [],
        int $durationSeconds = 8,
        string $resolution = '720p',
        string $aspectRatio = '16:9',
        ?string $model = null,
        string $delivery = self::DELIVERY_INLINE,
    ): GeneratedVideo {
        $summary = $this->describeRequest($prompt, $references, $durationSeconds, $resolution, $aspectRatio, $model, $delivery);
        $body = $this->body($prompt, $references, $durationSeconds, $resolution, $aspectRatio, $summary['model'], $delivery);

        $encoded = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($encoded) > self::MAX_REQUEST_BYTES) {
            throw GeminiInvalidRequest::withoutStatus('request_too_large', sprintf(
                'the request has %d bytes with the reference images; the maximum is %d. Use fewer or smaller images.',
                strlen($encoded),
                self::MAX_REQUEST_BYTES,
            ));
        }
        unset($encoded);

        $response = $this->post($body);
        unset($body);

        $length = strlen($response->body());
        if ($length > self::MAX_RESPONSE_BYTES) {
            throw GeminiInvalidResponse::because(sprintf('the response has %d bytes; the maximum is %d.', $length, self::MAX_RESPONSE_BYTES))->withoutRetry();
        }

        $data = $response->json();
        if (! is_array($data) || array_is_list($data)) {
            throw GeminiInvalidResponse::because('the response is not a JSON object.')->withoutRetry();
        }

        return $this->video($data, $summary, $durationSeconds, $resolution, count($references), $delivery);
    }

    /**
     * The request {@see generate()} would send, without the image bytes (each image described by MIME type, label,
     * size and sha256): for `request.json` and the confirmation. Validates the parameters like {@see generate()}.
     *
     * @param  list<ReferenceImage>  $references
     * @return array{model: string, input: list<array<string, mixed>>, response_format: array<string, string>, store: bool}
     *
     * @throws GeminiException
     */
    public function describeRequest(
        string $prompt,
        array $references = [],
        int $durationSeconds = 8,
        string $resolution = '720p',
        string $aspectRatio = '16:9',
        ?string $model = null,
        string $delivery = self::DELIVERY_INLINE,
    ): array {
        $model = $this->validate($prompt, $references, $durationSeconds, $resolution, $aspectRatio, $model, $delivery);

        return [
            'model' => $model,
            'input' => [
                ...array_map(fn (ReferenceImage $image): array => $image->summary(), $references),
                ['type' => 'text', 'text' => $prompt],
            ],
            'response_format' => $this->responseFormat($durationSeconds, $resolution, $aspectRatio, $delivery),
            'store' => $delivery === self::DELIVERY_URI,
        ];
    }

    /**
     * @param  list<ReferenceImage>  $references
     * @return string the model id to use
     *
     * @throws GeminiException
     */
    private function validate(
        string $prompt,
        array $references,
        int $durationSeconds,
        string $resolution,
        string $aspectRatio,
        ?string $model,
        string $delivery,
    ): string {
        if (trim($prompt) === '') {
            throw GeminiInvalidRequest::withoutStatus('empty_prompt', 'the prompt is empty.');
        }

        if ($model !== null && trim($model) === '') {
            throw GeminiInvalidRequest::withoutStatus('invalid_model', 'the model id is empty.');
        }

        if ($durationSeconds < self::MIN_DURATION_SECONDS || $durationSeconds > self::MAX_DURATION_SECONDS) {
            throw GeminiInvalidRequest::withoutStatus('invalid_duration', sprintf('the duration must be %d–%d seconds.', self::MIN_DURATION_SECONDS, self::MAX_DURATION_SECONDS));
        }

        if (! in_array($resolution, self::RESOLUTIONS, true)) {
            throw GeminiInvalidRequest::withoutStatus('invalid_resolution', sprintf('the resolution must be one of %s.', implode(', ', self::RESOLUTIONS)));
        }

        if (! in_array($aspectRatio, self::ASPECT_RATIOS, true)) {
            throw GeminiInvalidRequest::withoutStatus('invalid_aspect_ratio', sprintf('the aspect ratio must be one of %s.', implode(', ', self::ASPECT_RATIOS)));
        }

        if (! in_array($delivery, self::DELIVERIES, true)) {
            throw GeminiInvalidRequest::withoutStatus('invalid_delivery', sprintf('the delivery must be one of %s.', implode(', ', self::DELIVERIES)));
        }

        if (count($references) > self::MAX_REFERENCE_IMAGES) {
            throw GeminiInvalidRequest::withoutStatus('too_many_references', sprintf('at most %d reference images, got %d.', self::MAX_REFERENCE_IMAGES, count($references)));
        }

        if ($this->apiKey === null) {
            throw GeminiAuthFailed::withoutStatus('missing_api_key', 'GEMINI_API_KEY is not set.');
        }

        return $model !== null ? trim($model) : $this->model;
    }

    /**
     * @param  list<ReferenceImage>  $references
     * @return array<string, mixed>
     */
    private function body(string $prompt, array $references, int $durationSeconds, string $resolution, string $aspectRatio, string $model, string $delivery): array
    {
        return [
            'model' => $model,
            'input' => [
                ...array_map(fn (ReferenceImage $image): array => $image->part(), $references),
                ['type' => 'text', 'text' => $prompt],
            ],
            'response_format' => $this->responseFormat($durationSeconds, $resolution, $aspectRatio, $delivery),
            'store' => $delivery === self::DELIVERY_URI,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function responseFormat(int $durationSeconds, string $resolution, string $aspectRatio, string $delivery): array
    {
        $format = [
            'type' => 'video',
            'duration' => "{$durationSeconds}s",
            'resolution' => $resolution,
            'aspect_ratio' => $aspectRatio,
        ];

        if ($delivery === self::DELIVERY_URI) {
            $format['delivery'] = self::DELIVERY_URI;
        }

        return $format;
    }

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws GeminiException
     */
    private function post(array $body): Response
    {
        try {
            $response = $this->request()->acceptJson()->asJson()->timeout($this->timeoutSeconds)->post('/v1beta/interactions', $body);
        } catch (ConnectionException $exception) {
            // The original message is never kept: it may carry request details.
            if (self::isTimeout($exception)) {
                throw GeminiVideoTimedOut::request($this->timeoutSeconds);
            }

            throw GeminiServerError::withoutStatus('connection_failed', 'could not reach the API.');
        }

        if (! $response->successful()) {
            throw GeminiException::fromResponse($response, $this->redact(...));
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $request
     *
     * @throws GeminiException
     */
    private function video(array $data, array $request, int $durationSeconds, string $resolution, int $references, string $delivery): GeneratedVideo
    {
        $shape = [];
        $videos = [];
        $texts = [];

        $output = $data['output_video'] ?? null;
        if (is_array($output)) {
            $shape[] = 'output_video';
            $block = self::videoBlock($output, 'output_video', $shape);
            if ($block !== null) {
                $videos[] = $block;
            }
        }

        if (is_string($data['output_text'] ?? null) && trim($data['output_text']) !== '') {
            $shape[] = 'output_text';
            $texts[] = $data['output_text'];
        }

        foreach (is_array($data['steps'] ?? null) ? $data['steps'] : [] as $step) {
            $type = is_array($step) && is_string($step['type'] ?? null) ? $step['type'] : '?';
            $shape[] = "steps[{$type}]";

            if ($type !== 'model_output' || ! is_array($step['content'] ?? null)) {
                continue;
            }

            foreach ($step['content'] as $block) {
                $blockType = is_array($block) && is_string($block['type'] ?? null) ? $block['type'] : '?';
                $shape[] = "steps[model_output].content[{$blockType}]";

                if ($blockType === 'video' && is_array($block)) {
                    $video = self::videoBlock($block, 'steps[model_output].content[video]', $shape);
                    if ($video !== null) {
                        $videos[] = $video;
                    }
                } elseif ($blockType === 'text' && is_array($block) && is_string($block['text'] ?? null) && trim($block['text']) !== '') {
                    $texts[] = $block['text'];
                }
            }
        }

        $status = is_string($data['status'] ?? null) ? $data['status'] : null;
        if ($status !== null) {
            $shape[] = "status={$status}";
        }

        $usage = VideoUsage::fromResponse($data['usage'] ?? null, $durationSeconds, $resolution, $references, count($videos));
        if ($usage !== null) {
            $shape[] = 'usage';
        }

        $shape = array_values(array_unique($shape));
        $interactionId = is_string($data['id'] ?? null) && $data['id'] !== '' ? $data['id'] : null;

        Log::info('Gemini Omni answered.', [
            'interaction_id' => $interactionId,
            'response_shape' => $shape,
            'usage_shape' => $usage?->rawShape,
        ]);

        if ($videos === []) {
            if ($texts !== []) {
                throw GeminiVideoBlocked::withRefusal($this->redact(implode(' ', array_unique($texts))), $usage);
            }

            throw GeminiInvalidResponse::because($status !== null && $status !== 'completed'
                ? "the interaction status is «{$status}» and it has no video."
                : 'the response has no video and no text.')->withoutRetry();
        }

        $video = $videos[0];
        $usage ??= VideoUsage::estimate($durationSeconds, $resolution, $references);
        $polls = 0;
        $fileUri = null;

        if ($video['data'] !== null) {
            $bytes = base64_decode($video['data'], true);
            if ($bytes === false || $bytes === '') {
                throw GeminiInvalidResponse::because('the video data is not valid base64.')->withoutRetry();
            }
        } else {
            $fileUri = (string) $video['uri'];
            $fileId = self::fileId($fileUri)
                ?? throw GeminiInvalidResponse::because('the video URI does not name a Gemini file.')->withoutRetry();
            $polls = $this->waitUntilActive($fileId);
            $bytes = $this->download($fileId);
        }

        if (strlen($bytes) > self::MAX_VIDEO_BYTES) {
            throw GeminiInvalidResponse::because(sprintf('the video has %d bytes; the maximum is %d.', strlen($bytes), self::MAX_VIDEO_BYTES))->withoutRetry();
        }

        return new GeneratedVideo(
            bytes: $bytes,
            mimeType: $video['mime'] ?? GeneratedVideo::MIME_MP4,
            usage: $usage,
            interactionId: $interactionId,
            delivery: $delivery,
            fileUri: $fileUri,
            responseShape: $shape,
            request: $request,
            response: $this->withoutMedia($data),
            filePolls: $polls,
        );
    }

    /**
     * A video block with inline `data` or a `uri`; null when it has neither.
     *
     * @param  array<array-key, mixed>  $block
     * @param  list<string>  $shape
     * @return array{data: ?string, uri: ?string, mime: ?string}|null
     */
    private static function videoBlock(array $block, string $name, array &$shape): ?array
    {
        $data = is_string($block['data'] ?? null) && $block['data'] !== '' ? $block['data'] : null;
        $uri = is_string($block['uri'] ?? null) && trim($block['uri']) !== '' ? trim($block['uri']) : null;
        $mime = is_string($block['mime_type'] ?? null) && $block['mime_type'] !== '' ? $block['mime_type'] : null;

        foreach (['data' => $data, 'uri' => $uri, 'mime_type' => $mime] as $field => $value) {
            if ($value !== null) {
                $shape[] = "{$name}.{$field}";
            }
        }

        return $data === null && $uri === null ? null : ['data' => $data, 'uri' => $uri, 'mime' => $mime];
    }

    /**
     * The file id of a Gemini file URI (`https://…/v1beta/files/<id>:download?alt=media`, `files/<id>`); null when
     * the URI does not name one.
     */
    public static function fileId(string $uri): ?string
    {
        return preg_match(self::FILE_ID_PATTERN, $uri, $match) === 1 ? $match[1] : null;
    }

    /**
     * Polls the file until `ACTIVE`; returns the number of reads. Retryable errors (429, 5xx, connection) keep
     * polling until the limit; other errors are thrown; `FAILED` → {@see GeminiInvalidResponse}.
     *
     * @throws GeminiException
     */
    private function waitUntilActive(string $fileId): int
    {
        $deadline = CarbonImmutable::now()->addSeconds($this->timeoutSeconds);
        $polls = 0;
        $state = 'unknown';

        while (true) {
            $polls++;

            try {
                $response = $this->request()->acceptJson()->timeout(30)->get("/v1beta/files/{$fileId}");
            } catch (ConnectionException) {
                $response = null;
                $state = 'connection_failed';
            }

            if ($response !== null && $response->successful()) {
                $state = is_string($response->json('state')) ? strtoupper($response->json('state')) : 'unknown';

                if ($state === 'ACTIVE') {
                    return $polls;
                }

                if ($state === 'FAILED') {
                    throw GeminiInvalidResponse::because("the video file {$fileId} failed processing.")->withoutRetry();
                }
            } elseif ($response !== null) {
                $exception = GeminiException::fromResponse($response, $this->redact(...));
                if (! $exception->isRetryable()) {
                    throw $exception;
                }

                $state = "HTTP {$response->status()}";
            }

            $remaining = (int) ceil(CarbonImmutable::now()->diffInSeconds($deadline, false));
            if ($remaining <= 0) {
                throw GeminiVideoTimedOut::file($fileId, $this->timeoutSeconds, $state);
            }

            Sleep::for(min($this->pollSeconds, $remaining))->seconds();
        }
    }

    /**
     * @throws GeminiException
     */
    private function download(string $fileId): string
    {
        try {
            $response = $this->request()->accept('*/*')->timeout($this->timeoutSeconds)->get("/v1beta/files/{$fileId}:download", ['alt' => 'media']);
        } catch (ConnectionException) {
            throw GeminiServerError::withoutStatus('connection_failed', "could not download the video file {$fileId}.");
        }

        if (! $response->successful()) {
            throw GeminiException::fromResponse($response, $this->redact(...));
        }

        $bytes = $response->body();
        if ($bytes === '') {
            throw GeminiInvalidResponse::because("the video file {$fileId} is empty.")->withoutRetry();
        }

        return $bytes;
    }

    /**
     * Base request with the key and revision headers, on the configured base URL only.
     *
     * @throws GeminiException
     */
    private function request(): PendingRequest
    {
        if ($this->apiKey === null) {
            throw GeminiAuthFailed::withoutStatus('missing_api_key', 'GEMINI_API_KEY is not set.');
        }

        return $this->http
            ->baseUrl($this->baseUrl)
            ->withHeaders(['x-goog-api-key' => $this->apiKey, 'Api-Revision' => $this->apiRevision]);
    }

    /**
     * The answer without the media bytes (`data` strings replaced by their length) and without the key.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function withoutMedia(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($key === 'data' && is_string($value)) {
                $data[$key] = sprintf('[%d base64 characters omitted]', strlen($value));
            } elseif (is_array($value)) {
                $data[$key] = $this->withoutMedia($value);
            } elseif (is_string($value)) {
                $data[$key] = $this->redact($value);
            }
        }

        return $data;
    }

    private static function isTimeout(ConnectionException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'curl error 28') || str_contains($message, 'timed out');
    }

    /**
     * The API key never appears in a text taken from an API response. Takes the text, never the key.
     */
    private function redact(string $text): string
    {
        return $this->apiKey === null ? $text : str_replace($this->apiKey, '[redacted]', $text);
    }
}
