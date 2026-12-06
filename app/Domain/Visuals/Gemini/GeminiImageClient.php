<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * Gemini image generation (decision 72; Laravel HTTP client, no SDK):
 * `POST /v1beta/interactions` with headers `x-goog-api-key` and `Api-Revision`.
 *
 * Reads `config('services.gemini')` and the model from `config('pipeline.visuals.model')` when built. Never retries
 * (the job does, using {@see GeminiException::isRetryable()}); never logs the key. The key lives only in a private
 * property: it is never a method argument (so never in a stack trace), and connection errors are rethrown without
 * the original exception attached.
 *
 * The response is parsed defensively, both shapes: the convenience `output_image.data` (base64) and the full
 * `steps[]` where a `model_output` step has `content[]` blocks (`{type: image, data}` or `{type: text, text}`).
 * No image but some text → {@see GeminiBlocked} with that text as the refusal reason (the response shape is logged,
 * never the key). A 2xx answer that cannot be used → {@see GeminiInvalidResponse}.
 *
 * The response's `usage` (decision 88) is parsed into a {@see GeminiUsage}: on the image, and on the refusal and
 * unusable-answer exceptions (`usage`, null when the answer had none). An image without `usage` carries the
 * estimate of one image of the requested size.
 *
 * The body cap ({@see MAX_RESPONSE_BYTES}) is checked once the body is read; the HTTP timeout bounds the download.
 */
final class GeminiImageClient
{
    public const string DEFAULT_MODEL = 'gemini-nano-banana-2.1';

    /** @var list<string> */
    public const array SIZES = ['1K', '2K', '4K'];

    /** Thinking levels accepted by `generation_config.thinking_level` (Nano Banana 2.1: minimal, medium, high; default medium). */
    public const array THINKING_LEVELS = ['minimal', 'medium', 'high'];

    /** Largest response body accepted (a 4K PNG in base64 is well below it). */
    public const int MAX_RESPONSE_BYTES = 20 * 1024 * 1024;

    /** Largest relative difference between the image's aspect ratio and the requested one. */
    public const float ASPECT_TOLERANCE = 0.02;

    /** Reference images accepted by Nano Banana 2.1 in one request. */
    public const int MAX_INPUT_IMAGES = 14;

    private const string ASPECT_RATIO_PATTERN = '/^[1-9]\d?:[1-9]\d?$/';

    private readonly ?string $apiKey;

    private readonly string $baseUrl;

    private readonly string $apiRevision;

    private readonly int $timeoutSeconds;

    public readonly string $model;

    /** `config('pipeline.visuals.thinking_level')` when valid; null = not sent (model default). */
    public readonly ?string $thinkingLevel;

    public function __construct(private readonly HttpFactory $http)
    {
        $key = config('services.gemini.key');
        $baseUrl = config('services.gemini.base_url');
        $revision = config('services.gemini.api_revision');
        $timeout = config('services.gemini.timeout');
        $model = config('pipeline.visuals.model');
        $thinking = config('pipeline.visuals.thinking_level');

        $this->apiKey = is_string($key) && trim($key) !== '' ? trim($key) : null;
        $this->baseUrl = is_string($baseUrl) && $baseUrl !== '' ? rtrim($baseUrl, '/') : 'https://generativelanguage.googleapis.com';
        $this->apiRevision = is_string($revision) && $revision !== '' ? $revision : '2026-05-20';
        $this->timeoutSeconds = is_int($timeout) && $timeout > 0 ? $timeout : 120;
        $this->model = is_string($model) && $model !== '' ? $model : self::DEFAULT_MODEL;
        $this->thinkingLevel = is_string($thinking) && in_array($thinking, self::THINKING_LEVELS, true) ? $thinking : null;
    }

    public function hasApiKey(): bool
    {
        return $this->apiKey !== null;
    }

    /**
     * Generates one image.
     *
     * The answer must be a usable image ({@see GeminiInvalidResponse} otherwise): body at most
     * {@see MAX_RESPONSE_BYTES}, a PNG/JPEG that GD decodes, at most {@see GeneratedImage::MAX_DIMENSION} px per
     * side, and an aspect ratio within {@see ASPECT_TOLERANCE} of `$aspectRatio`.
     *
     * @param  string  $aspectRatio  e.g. `16:9`, `9:16`
     * @param  string  $size  `1K`, `2K` or `4K`
     * @param  string|null  $model  model id; null = the configured one ({@see $model})
     * @param  ?string  $thinkingLevel  `minimal|medium|high`; null = `config('pipeline.visuals.thinking_level')`, and when that is
     *                                  null too the field is not sent (the model's default applies)
     * @param  list<InputImage>  $inputImages  reference images sent before the prompt as inline image parts, in order
     *                                         (decision 104); empty: `input` is the prompt text, as before
     *
     * @throws GeminiException (invalid size, aspect ratio, model, thinking level, input image or empty prompt are refused before calling)
     */
    public function generate(
        string $prompt,
        string $aspectRatio,
        string $size = '1K',
        ?string $model = null,
        ?string $thinkingLevel = null,
        array $inputImages = [],
    ): GeneratedImage {
        $thinkingLevel ??= $this->thinkingLevel;
        if ($thinkingLevel !== null && ! in_array($thinkingLevel, self::THINKING_LEVELS, true)) {
            throw GeminiInvalidRequest::withoutStatus('invalid_thinking_level', sprintf('thinking level must be one of %s.', implode(', ', self::THINKING_LEVELS)));
        }

        if (trim($prompt) === '') {
            throw GeminiInvalidRequest::withoutStatus('empty_prompt', 'the prompt is empty.');
        }

        if ($model !== null && trim($model) === '') {
            throw GeminiInvalidRequest::withoutStatus('invalid_model', 'the model id is empty.');
        }

        if (! in_array($size, self::SIZES, true)) {
            throw GeminiInvalidRequest::withoutStatus('invalid_size', sprintf('image size must be one of %s.', implode(', ', self::SIZES)));
        }

        if (preg_match(self::ASPECT_RATIO_PATTERN, $aspectRatio) !== 1) {
            throw GeminiInvalidRequest::withoutStatus('invalid_aspect_ratio', 'aspect ratio must look like 16:9.');
        }

        if (count($inputImages) > self::MAX_INPUT_IMAGES) {
            throw GeminiInvalidRequest::withoutStatus('too_many_input_images', sprintf('at most %d input images.', self::MAX_INPUT_IMAGES));
        }

        $parts = [];
        foreach ($inputImages as $image) {
            if (! in_array($image->mimeType, InputImage::MIME_TYPES, true) || $image->bytes === '') {
                throw GeminiInvalidRequest::withoutStatus('invalid_input_image', 'input images must be non-empty PNG, JPEG or WebP.');
            }

            $parts[] = ['type' => 'image', 'mime_type' => $image->mimeType, 'data' => base64_encode($image->bytes)];
        }

        $body = [
            'model' => $model ?? $this->model,
            'input' => $parts === [] ? $prompt : [...$parts, ['type' => 'text', 'text' => $prompt]],
            'response_format' => [
                'type' => 'image',
                'mime_type' => GeneratedImage::MIME_JPEG,
                'aspect_ratio' => $aspectRatio,
                'image_size' => $size,
            ],
        ];

        if ($thinkingLevel !== null) {
            $body['generation_config'] = ['thinking_level' => $thinkingLevel];
        }

        $response = $this->send($body);

        $length = strlen($response->body());
        if ($length > self::MAX_RESPONSE_BYTES) {
            throw GeminiInvalidResponse::because(sprintf('the response has %d bytes; the maximum is %d.', $length, self::MAX_RESPONSE_BYTES));
        }

        $image = $this->parse($response->json(), $size, count($inputImages));

        if (! $image->matchesAspectRatio($aspectRatio, self::ASPECT_TOLERANCE)) {
            throw GeminiInvalidResponse::because(sprintf('the image is %d×%d px, not %s.', $image->width, $image->height, $aspectRatio))
                ->withUsage($image->usage->isFromResponse() ? $image->usage : null);
        }

        return $image;
    }

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws GeminiException
     */
    private function send(array $body): Response
    {
        if ($this->apiKey === null) {
            throw GeminiAuthFailed::withoutStatus('missing_api_key', 'GEMINI_API_KEY is not set.');
        }

        try {
            $response = $this->http
                ->baseUrl($this->baseUrl)
                ->withHeaders(['x-goog-api-key' => $this->apiKey, 'Api-Revision' => $this->apiRevision])
                ->acceptJson()
                ->asJson()
                ->timeout($this->timeoutSeconds)
                ->post('/v1beta/interactions', $body);
        } catch (ConnectionException) {
            throw GeminiServerError::withoutStatus('connection_failed', 'could not reach the API.');
        }

        if (! $response->successful()) {
            throw GeminiException::fromResponse($response, $this->redact(...));
        }

        return $response;
    }

    /**
     * @param  string  $size  requested size, for the token estimate when the response has no usable `usage`
     * @param  int  $inputImages  input images sent, for the same estimate
     *
     * @throws GeminiException
     */
    private function parse(mixed $data, string $size, int $inputImages = 0): GeneratedImage
    {
        if (! is_array($data)) {
            throw GeminiInvalidResponse::because('the response is not a JSON object.');
        }

        $shape = [];
        $images = [];
        $texts = [];

        $output = $data['output_image'] ?? null;
        if (is_array($output)) {
            $shape[] = 'output_image';
            if (is_string($output['data'] ?? null) && $output['data'] !== '') {
                $shape[] = 'output_image.data';
                $images[] = $output['data'];
            }
            if (is_string($output['mime_type'] ?? null)) {
                $shape[] = 'output_image.mime_type';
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

                if ($blockType === 'image' && is_string($block['data'] ?? null) && $block['data'] !== '') {
                    $images[] = $block['data'];
                } elseif ($blockType === 'text' && is_string($block['text'] ?? null) && trim($block['text']) !== '') {
                    $texts[] = $block['text'];
                }
            }
        }

        $usage = GeminiUsage::fromResponse($data['usage'] ?? null, $size, count($images), $texts !== []);
        if ($usage !== null) {
            $shape[] = 'usage';
        }

        $shape = array_values(array_unique($shape));

        if ($images === []) {
            if ($texts !== []) {
                // A refusal is recorded only when its usage reports output or thinking tokens (it was billed).
                Log::warning('Gemini answered without an image (treated as a refusal).', [
                    'response_shape' => $shape,
                    'usage_shape' => $usage?->rawShape,
                ]);

                throw GeminiBlocked::withRefusal($this->redact(implode(' ', array_unique($texts))))->withUsage($usage);
            }

            throw GeminiInvalidResponse::because('the response has no image and no text.')->withUsage($usage);
        }

        $bytes = base64_decode($images[0], true);
        if ($bytes === false || $bytes === '') {
            throw GeminiInvalidResponse::because('the image data is not valid base64.')->withUsage($usage);
        }

        try {
            return GeneratedImage::fromBytes($bytes, $usage ?? GeminiUsage::estimate($size, $inputImages), $shape);
        } catch (GeminiInvalidResponse $exception) {
            throw $exception->withUsage($usage);
        }
    }

    /**
     * The API key never appears in a text taken from an API response. Takes the text, never the key.
     */
    private function redact(string $text): string
    {
        return $this->apiKey === null ? $text : str_replace($this->apiKey, '[redacted]', $text);
    }
}
