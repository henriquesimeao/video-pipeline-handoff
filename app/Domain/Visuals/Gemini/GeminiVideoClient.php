<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini;

use App\Domain\Visuals\Gemini\Video\ContentLengthGuard;
use App\Domain\Visuals\Gemini\Video\GeminiVideoBlocked;
use App\Domain\Visuals\Gemini\Video\GeminiVideoTimedOut;
use App\Domain\Visuals\Gemini\Video\GeneratedVideo;
use App\Domain\Visuals\Gemini\Video\ReferenceImage;
use App\Domain\Visuals\Gemini\Video\VideoFailureContext;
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
 *   `pipeline.character.omni_poll_seconds` until `ACTIVE`, then downloads the file. Polling and download share ONE
 *   deadline of `omni_timeout_seconds` (then {@see GeminiVideoTimedOut}); the download retries up to
 *   {@see DOWNLOAD_RETRIES} times on 429, 5xx and connection errors, waiting the poll interval or the `Retry-After`
 *   the API asked for, whichever is longer. The download goes to the answer's URI only when it is `https` on the
 *   configured Gemini host and a `:download` URL without credentials; otherwise only the file id is taken from it
 *   and `GET /v1beta/files/{id}:download?alt=media` is used. The key is sent to the configured host only, never to
 *   a host named in a response.
 * - Both modes are synchronous: an interaction that answers `in_progress`/`queued` without a video is an error (the
 *   spike does not poll interactions: `store` is false for inline delivery).
 *
 * The answer is parsed defensively: the REST shape `steps[model_output].content[{type: video, data|uri,
 * mime_type}]` and the SDK convenience `output_video`. No video but some text → {@see GeminiVideoBlocked}; a 2xx
 * that cannot be used → {@see GeminiInvalidResponse} (not retried: a new call pays for a new clip). `usage` is
 * parsed into a {@see VideoUsage} (the estimate when absent) and its shape is logged.
 *
 * Any failure after a 2xx answer (refusal, unusable answer, failed download, timeout waiting for the file) carries a
 * {@see VideoFailureContext} (the parsed usage, the file id and the answer without media): Google generated and
 * billed the clip even though there is none to use.
 *
 * Sizes: a `Content-Length` above the cap aborts the transfer before the body is read ({@see ContentLengthGuard});
 * the download streams to a temporary file and checks its real size. Caps: `omni_max_response_bytes` (the
 * interaction answer) and `omni_max_video_bytes` (the clip), defaulting to {@see MAX_RESPONSE_BYTES} and
 * {@see MAX_VIDEO_BYTES}.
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

    /** Retries of the file download after the first attempt (429, 5xx, connection errors). */
    public const int DOWNLOAD_RETRIES = 3;

    /** Interaction statuses that mean "still generating": the spike only handles synchronous answers. */
    private const array IN_FLIGHT_STATUSES = ['in_progress', 'queued', 'running', 'pending'];

    private const string FILE_ID_PATTERN = '/(?:^|\/)files\/([A-Za-z0-9][A-Za-z0-9_-]{0,127})(?=$|[:\/?#])/';

    private readonly ?string $apiKey;

    private readonly string $baseUrl;

    private readonly string $apiRevision;

    public readonly string $model;

    public readonly int $timeoutSeconds;

    public readonly int $pollSeconds;

    public readonly int $maxVideoBytes;

    public readonly int $maxResponseBytes;

    public function __construct(private readonly HttpFactory $http)
    {
        $key = config('services.gemini.key');
        $baseUrl = config('services.gemini.base_url');
        $revision = config('services.gemini.api_revision');
        $model = config('pipeline.character.omni_model');
        $timeout = config('pipeline.character.omni_timeout_seconds');
        $poll = config('pipeline.character.omni_poll_seconds');
        $maxVideo = config('pipeline.character.omni_max_video_bytes');
        $maxResponse = config('pipeline.character.omni_max_response_bytes');

        $this->apiKey = is_string($key) && trim($key) !== '' ? trim($key) : null;
        $this->baseUrl = is_string($baseUrl) && $baseUrl !== '' ? rtrim($baseUrl, '/') : 'https://generativelanguage.googleapis.com';
        $this->apiRevision = is_string($revision) && $revision !== '' ? $revision : '2026-05-20';
        $this->model = is_string($model) && trim($model) !== '' ? trim($model) : self::DEFAULT_MODEL;
        $this->timeoutSeconds = is_int($timeout) && $timeout > 0 ? $timeout : 600;
        $this->pollSeconds = is_int($poll) && $poll > 0 ? $poll : 5;
        $this->maxVideoBytes = is_int($maxVideo) && $maxVideo > 0 ? $maxVideo : self::MAX_VIDEO_BYTES;
        $this->maxResponseBytes = is_int($maxResponse) && $maxResponse > 0 ? $maxResponse : self::MAX_RESPONSE_BYTES;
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
        if ($length > $this->maxResponseBytes) {
            throw self::unusableAfterAnswer(sprintf('the response has %d bytes; the maximum is %d.', $length, $this->maxResponseBytes));
        }

        $data = $response->json();
        if (! is_array($data) || array_is_list($data)) {
            throw self::unusableAfterAnswer('the response is not a JSON object.');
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
        $guard = new ContentLengthGuard($this->maxResponseBytes);

        try {
            $response = $this->request()->acceptJson()->asJson()->timeout($this->timeoutSeconds)
                ->withOptions(['on_headers' => $guard])
                ->post('/v1beta/interactions', $body);
        } catch (ConnectionException $exception) {
            if ($guard->tripped() !== null) {
                throw self::unusableAfterAnswer(self::tooLargeMessage($guard->tripped(), $this->maxResponseBytes, 'the response'));
            }

            // The original message is never kept: it may carry request details.
            if (self::isTimeout($exception)) {
                throw GeminiVideoTimedOut::request($this->timeoutSeconds);
            }

            throw GeminiServerError::withoutStatus('connection_failed', 'could not reach the API.');
        }

        if ($response->successful() && $guard->check($response) !== null) {
            throw self::unusableAfterAnswer(self::tooLargeMessage($guard->tripped(), $this->maxResponseBytes, 'the response'));
        }

        if (! $response->successful()) {
            throw GeminiException::fromResponse($response, $this->redact(...));
        }

        return $response;
    }

    /**
     * Text of the refusal of a body by its announced size (`Content-Length`).
     */
    private static function tooLargeMessage(?int $announced, int $max, string $what): string
    {
        return sprintf('%s announces %d bytes (Content-Length); the maximum is %d.', $what, $announced ?? 0, $max);
    }

    /**
     * A 2xx answer that cannot be used (not retried: a new call pays for a new clip); carries an empty context
     * because the answer was not read. Failures after the answer was parsed get theirs in {@see video()}.
     */
    private static function unusableAfterAnswer(string $reason): GeminiInvalidResponse
    {
        $exception = GeminiInvalidResponse::because($reason)->withoutRetry();
        VideoFailureContext::attach($exception, null, null, []);

        return $exception;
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
        $answer = $this->withoutMedia($data);

        Log::info('Gemini Omni answered.', [
            'interaction_id' => $interactionId,
            'response_shape' => $shape,
            'usage_shape' => $usage?->rawShape,
        ]);

        $fileId = null;

        try {
            if ($videos === []) {
                if ($texts !== []) {
                    throw GeminiVideoBlocked::withRefusal($this->redact(implode(' ', array_unique($texts))), $usage);
                }

                if ($status !== null && in_array(strtolower($status), self::IN_FLIGHT_STATUSES, true)) {
                    throw GeminiInvalidResponse::because(sprintf(
                        'a interação respondeu «%s» sem vídeo (id %s): o spike só aceita a resposta síncrona, sem geração em segundo plano nem leitura posterior da interação. O clipe pode ter sido cobrado.',
                        $status,
                        $interactionId ?? '—',
                    ))->withoutRetry();
                }

                throw GeminiInvalidResponse::because($status !== null && $status !== 'completed'
                    ? "the interaction status is «{$status}» and it has no video."
                    : 'the response has no video and no text.')->withoutRetry();
            }

            $video = $videos[0];
            $billed = $usage ?? VideoUsage::estimate($durationSeconds, $resolution, $references);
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
                $deadline = CarbonImmutable::now()->addSeconds($this->timeoutSeconds);
                $polls = $this->waitUntilActive($fileId, $deadline);
                $bytes = $this->download($fileId, $fileUri, $deadline);
            }

            if (strlen($bytes) > $this->maxVideoBytes) {
                throw GeminiInvalidResponse::because(sprintf('the video has %d bytes; the maximum is %d.', strlen($bytes), $this->maxVideoBytes))->withoutRetry();
            }

            return new GeneratedVideo(
                bytes: $bytes,
                mimeType: $video['mime'] ?? GeneratedVideo::MIME_MP4,
                usage: $billed,
                interactionId: $interactionId,
                delivery: $delivery,
                fileUri: $fileUri,
                responseShape: $shape,
                request: $request,
                response: $answer,
                filePolls: $polls,
            );
        } catch (GeminiException $exception) {
            VideoFailureContext::attach($exception, $usage, $fileId, $answer);

            throw $exception;
        }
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
     * Polls the file until `ACTIVE` or until the shared `$deadline`; returns the number of reads. Retryable errors
     * (429, 5xx, connection) keep polling until the deadline; other errors are thrown; `FAILED` →
     * {@see GeminiInvalidResponse}.
     *
     * @throws GeminiException
     */
    private function waitUntilActive(string $fileId, CarbonImmutable $deadline): int
    {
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
     * The URL the clip of a `delivery: uri` answer is downloaded from: the answer's own URI when it is `https` on the
     * configured Gemini host, has no credentials or fragment, names this file's `:download` and asks for
     * `alt=media` (Google serves it under `/download/v1beta/files/<id>:download`); otherwise only the file id is
     * used: `<base URL>/v1beta/files/<id>:download?alt=media`. The key is sent to this URL, so the host test is
     * strict: a URI naming any other host never receives it.
     */
    public function downloadUrl(string $fileId, ?string $uri = null): string
    {
        if ($uri !== null && $this->isTrustedDownloadUri($uri, $fileId)) {
            return $uri;
        }

        return "{$this->baseUrl}/v1beta/files/{$fileId}:download?alt=media";
    }

    private function isTrustedDownloadUri(string $uri, string $fileId): bool
    {
        $parts = parse_url($uri);
        $base = parse_url($this->baseUrl);

        if (! is_array($parts) || ! is_array($base) || ! isset($base['host'])) {
            return false;
        }

        parse_str($parts['query'] ?? '', $query);

        return ($base['scheme'] ?? '') === 'https'
            && ($parts['scheme'] ?? '') === 'https'
            && strtolower($parts['host'] ?? '') === strtolower($base['host'])
            && ($parts['port'] ?? null) === ($base['port'] ?? null)
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! isset($parts['fragment'])
            && preg_match('#^(?:/download)?/v1(?:beta\d*)?/files/'.preg_quote($fileId, '#').':download$#', $parts['path'] ?? '') === 1
            && ($query['alt'] ?? null) === 'media';
    }

    /**
     * Downloads the clip, within the shared `$deadline`: up to {@see DOWNLOAD_RETRIES} retries on retryable errors
     * (429, 5xx, connection), waiting the poll interval or the `Retry-After` of the error, whichever is longer.
     *
     * @throws GeminiException
     */
    private function download(string $fileId, ?string $uri, CarbonImmutable $deadline): string
    {
        $url = $this->downloadUrl($fileId, $uri);
        $retries = 0;
        $last = null;

        while (true) {
            $remaining = (int) ceil(CarbonImmutable::now()->diffInSeconds($deadline, false));

            if ($remaining <= 0) {
                throw $last ?? GeminiVideoTimedOut::file($fileId, $this->timeoutSeconds, 'ACTIVE, download not started');
            }

            try {
                return $this->downloadOnce($fileId, $url, $remaining);
            } catch (GeminiException $exception) {
                if (! $exception->isRetryable() || $retries >= self::DOWNLOAD_RETRIES) {
                    throw $exception;
                }

                $retries++;
                $last = $exception;
                Sleep::for(min(max($this->pollSeconds, $exception->retryAfterSeconds ?? 0), $remaining))->seconds();
            }
        }
    }

    /**
     * One download attempt, streamed to a temporary file (removed afterwards) so the size is checked on disk.
     *
     * @throws GeminiException
     */
    private function downloadOnce(string $fileId, string $url, int $timeoutSeconds): string
    {
        $path = tempnam(sys_get_temp_dir(), 'omni-clip-');
        if ($path === false) {
            throw GeminiInvalidResponse::because('could not create a temporary file for the download.')->withoutRetry();
        }

        $guard = new ContentLengthGuard($this->maxVideoBytes);

        try {
            try {
                $response = $this->request()->accept('*/*')->timeout($timeoutSeconds)->sink($path)
                    ->withOptions(['on_headers' => $guard])
                    ->get($url);
            } catch (ConnectionException) {
                if ($guard->tripped() !== null) {
                    throw GeminiInvalidResponse::because(self::tooLargeMessage($guard->tripped(), $this->maxVideoBytes, "the video file {$fileId}"))->withoutRetry();
                }

                throw GeminiServerError::withoutStatus('connection_failed', "could not download the video file {$fileId}.");
            }

            if (! $response->successful()) {
                throw GeminiException::fromResponse($response, $this->redact(...));
            }

            if ($guard->check($response) !== null) {
                throw GeminiInvalidResponse::because(self::tooLargeMessage($guard->tripped(), $this->maxVideoBytes, "the video file {$fileId}"))->withoutRetry();
            }

            clearstatcache(true, $path);
            $size = filesize($path);

            if ($size === false || $size === 0) {
                throw GeminiInvalidResponse::because("the video file {$fileId} is empty.")->withoutRetry();
            }

            if ($size > $this->maxVideoBytes) {
                throw GeminiInvalidResponse::because(sprintf('the video file %s has %d bytes; the maximum is %d.', $fileId, $size, $this->maxVideoBytes))->withoutRetry();
            }

            $bytes = file_get_contents($path);
            if ($bytes === false || $bytes === '') {
                throw GeminiInvalidResponse::because("the video file {$fileId} could not be read after the download.")->withoutRetry();
            }

            return $bytes;
        } finally {
            @unlink($path);
        }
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
