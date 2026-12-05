<?php

declare(strict_types=1);

use App\Domain\Visuals\Gemini\GeminiAuthFailed;
use App\Domain\Visuals\Gemini\GeminiBlocked;
use App\Domain\Visuals\Gemini\GeminiException;
use App\Domain\Visuals\Gemini\GeminiImageClient;
use App\Domain\Visuals\Gemini\GeminiInvalidRequest;
use App\Domain\Visuals\Gemini\GeminiInvalidResponse;
use App\Domain\Visuals\Gemini\GeminiRateLimited;
use App\Domain\Visuals\Gemini\GeminiServerError;
use App\Domain\Visuals\Gemini\GeneratedImage;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\VisualFakes;

const GEMINI_TEST_KEY = 'AIzaSy-test-secret-key-123';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('services.gemini.key', GEMINI_TEST_KEY);
});

function gemini(): GeminiImageClient
{
    return app(GeminiImageClient::class);
}

/**
 * Runs the call and returns the exception it threw.
 */
function geminiFailure(Closure $call): GeminiException
{
    try {
        $call();
    } catch (GeminiException $exception) {
        return $exception;
    }

    throw new RuntimeException('No GeminiException was thrown.');
}

it('posts the documented request with the key and revision headers', function (): void {
    VisualFakes::fakeApi();

    gemini()->generate('A red elevator', '16:9', '1K');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://generativelanguage.googleapis.com/v1beta/interactions'
        && $request->header('x-goog-api-key') === [GEMINI_TEST_KEY]
        && $request->header('Api-Revision') === ['2026-05-20']
        && $request->header('Content-Type') === ['application/json']
        && $request->data() === [
            'model' => 'gemini-nano-banana-2.1',
            'input' => 'A red elevator',
            'response_format' => ['type' => 'image', 'mime_type' => 'image/jpeg', 'aspect_ratio' => '16:9', 'image_size' => '1K'],
        ]);
});

it('reads the convenience output_image shape with the dimensions from the PNG header', function (): void {
    $png = VisualFakes::png(64, 36);
    VisualFakes::fakeApi(fn (): mixed => VisualFakes::outputImage($png));

    $image = gemini()->generate('A red elevator', '16:9');

    expect($image)->toBeInstanceOf(GeneratedImage::class)
        ->and($image->bytes)->toBe($png)
        ->and($image->mimeType)->toBe('image/png')
        ->and([$image->width, $image->height])->toBe([64, 36])
        ->and($image->extension())->toBe('png')
        ->and($image->responseShape)->toBe(['output_image', 'output_image.data', 'output_image.mime_type']);
});

it('reads the full steps shape and a JPEG', function (): void {
    $jpeg = VisualFakes::jpeg(18, 32);
    VisualFakes::fakeApi(fn (): mixed => VisualFakes::stepsImage($jpeg));

    $image = gemini()->generate('A red elevator', '9:16');

    expect($image->bytes)->toBe($jpeg)
        ->and($image->mimeType)->toBe('image/jpeg')
        ->and($image->extension())->toBe('jpg')
        ->and([$image->width, $image->height])->toBe([18, 32])
        ->and($image->responseShape)->toBe([
            'steps[user_input]',
            'steps[model_output]',
            'steps[model_output].content[text]',
            'steps[model_output].content[image]',
        ]);
    Http::assertSent(fn (Request $request): bool => $request['response_format']['aspect_ratio'] === '9:16');
});

it('treats text without an image as a refusal', function (): void {
    VisualFakes::fakeApi(fn (): mixed => VisualFakes::refusal("I can't create\nthat image."));

    $exception = geminiFailure(fn () => gemini()->generate('A celebrity', '16:9'));

    expect($exception)->toBeInstanceOf(GeminiBlocked::class)
        ->and($exception->isRetryable())->toBeFalse()
        ->and($exception->refusal)->toBe("I can't create that image.")
        ->and($exception->getMessage())->toBe("Gemini (blocked): I can't create that image.");
});

it('treats an answer with neither image nor text, or unreadable image data, as an invalid (paid) response', function (mixed $body): void {
    VisualFakes::fakeApi(fn (): mixed => Http::response($body));

    $exception = geminiFailure(fn () => gemini()->generate('A red elevator', '16:9'));

    expect($exception)->toBeInstanceOf(GeminiInvalidResponse::class)
        ->and($exception->errorCode)->toBe('invalid_response')
        ->and($exception->isRetryable())->toBeTrue()
        ->and($exception->withoutRetry()->isRetryable())->toBeFalse();
})->with([
    'empty object' => [['id' => 'x']],
    'not a JSON object' => ['plain text'],
    'invalid base64' => [['output_image' => ['data' => '***not base64***']]],
    'not an image' => [['output_image' => ['data' => base64_encode('GIF89a not really')]]],
    'empty steps' => [['steps' => [['type' => 'model_output', 'content' => []]]]],
    'truncated PNG' => [['output_image' => ['data' => base64_encode(substr(VisualFakes::png(), 0, 60))]]],
]);

it('maps HTTP errors to typed exceptions', function (int $status, array $body, string $class, bool $retryable, string $message): void {
    VisualFakes::fakeApi(fn (): mixed => Http::response($body, $status));

    $exception = geminiFailure(fn () => gemini()->generate('A red elevator', '16:9'));

    expect($exception)->toBeInstanceOf($class)
        ->and($exception->status)->toBe($status)
        ->and($exception->isRetryable())->toBe($retryable)
        ->and($exception->getMessage())->toBe($message);
})->with([
    '429' => [429, ['error' => ['code' => 429, 'message' => 'Quota exceeded', 'status' => 'RESOURCE_EXHAUSTED']], GeminiRateLimited::class, true, 'Gemini HTTP 429 (RESOURCE_EXHAUSTED): Quota exceeded'],
    '500' => [500, ['error' => ['code' => 500, 'message' => 'Internal', 'status' => 'INTERNAL']], GeminiServerError::class, true, 'Gemini HTTP 500 (INTERNAL): Internal'],
    '503 without body' => [503, [], GeminiServerError::class, true, 'Gemini HTTP 503'],
    '408' => [408, [], GeminiServerError::class, true, 'Gemini HTTP 408'],
    '401' => [401, ['error' => ['code' => 401, 'message' => 'Unauthenticated', 'status' => 'UNAUTHENTICATED']], GeminiAuthFailed::class, false, 'Gemini HTTP 401 (UNAUTHENTICATED): Unauthenticated'],
    '400 bad key' => [400, ['error' => ['code' => 400, 'message' => 'API key not valid.', 'status' => 'INVALID_ARGUMENT', 'details' => [['reason' => 'API_KEY_INVALID']]]], GeminiAuthFailed::class, false, 'Gemini HTTP 400 (INVALID_ARGUMENT): API key not valid.'],
    '400 invalid' => [400, ['error' => ['code' => 400, 'message' => 'Unsupported aspect ratio', 'status' => 'INVALID_ARGUMENT']], GeminiInvalidRequest::class, false, 'Gemini HTTP 400 (INVALID_ARGUMENT): Unsupported aspect ratio'],
]);

it('keeps the Retry-After of a 429', function (): void {
    VisualFakes::fakeApi(fn (): mixed => Http::response(['error' => ['status' => 'RESOURCE_EXHAUSTED']], 429, ['Retry-After' => '12']));

    $exception = geminiFailure(fn () => gemini()->generate('A red elevator', '16:9'));

    expect($exception)->toBeInstanceOf(GeminiRateLimited::class)
        ->and($exception->retryAfterSeconds)->toBe(12);
});

it('rethrows a connection error as a retryable server error', function (): void {
    Http::fake([VisualFakes::URL => Http::failedConnection('cURL error 28 key='.GEMINI_TEST_KEY)]);

    $exception = geminiFailure(fn () => gemini()->generate('A red elevator', '16:9'));

    expect($exception)->toBeInstanceOf(GeminiServerError::class)
        ->and($exception->errorCode)->toBe('connection_failed')
        ->and($exception->getPrevious())->toBeNull();
});

it('never shows the key in the exception text or its trace', function (Closure $fake): void {
    $fake();

    $exception = geminiFailure(fn () => gemini()->generate('A red elevator', '16:9'));

    expect((string) $exception)->not->toContain(GEMINI_TEST_KEY)
        ->and($exception->getTraceAsString())->not->toContain(GEMINI_TEST_KEY)
        ->and($exception->getMessage())->not->toContain(GEMINI_TEST_KEY);
})->with([
    'echoed in a 400' => [fn () => VisualFakes::fakeApi(fn (): mixed => Http::response(['error' => ['message' => 'API key '.GEMINI_TEST_KEY.' not valid', 'status' => 'INVALID_ARGUMENT']], 400))],
    '401' => [fn () => VisualFakes::fakeApi(fn (): mixed => Http::response(['error' => ['message' => 'nope']], 401))],
    '429' => [fn () => VisualFakes::fakeApi(fn (): mixed => Http::response([], 429))],
    'refusal' => [fn () => VisualFakes::fakeApi(fn (): mixed => VisualFakes::refusal('Key '.GEMINI_TEST_KEY.' refused'))],
    'connection' => [fn () => Http::fake([VisualFakes::URL => Http::failedConnection('timeout key='.GEMINI_TEST_KEY)])],
]);

it('refuses before calling without a key, with an invalid size, aspect ratio or an empty prompt', function (?string $key, string $prompt, string $aspect, string $size, string $class, string $code): void {
    config()->set('services.gemini.key', $key);
    Http::fake();

    $exception = geminiFailure(fn () => gemini()->generate($prompt, $aspect, $size));

    expect($exception)->toBeInstanceOf($class)
        ->and($exception->errorCode)->toBe($code)
        ->and($exception->status)->toBeNull();
    Http::assertNothingSent();
})->with([
    'no key' => [null, 'A red elevator', '16:9', '1K', GeminiAuthFailed::class, 'missing_api_key'],
    'blank key' => ['  ', 'A red elevator', '16:9', '1K', GeminiAuthFailed::class, 'missing_api_key'],
    'lowercase size' => [GEMINI_TEST_KEY, 'A red elevator', '16:9', '1k', GeminiInvalidRequest::class, 'invalid_size'],
    'aspect' => [GEMINI_TEST_KEY, 'A red elevator', 'wide', '1K', GeminiInvalidRequest::class, 'invalid_aspect_ratio'],
    'empty prompt' => [GEMINI_TEST_KEY, '   ', '16:9', '1K', GeminiInvalidRequest::class, 'empty_prompt'],
]);

it('reports whether a key is configured', function (): void {
    expect(gemini()->hasApiKey())->toBeTrue();

    config()->set('services.gemini.key', '');

    expect(gemini()->hasApiKey())->toBeFalse();
});

it('sends the given model instead of the configured one, and refuses an empty model before calling', function (): void {
    VisualFakes::fakeApi();

    gemini()->generate('A red elevator', '16:9', '1K', 'gemini-other-model');

    Http::assertSent(fn (Request $request): bool => $request['model'] === 'gemini-other-model');

    $exception = geminiFailure(fn () => gemini()->generate('A red elevator', '16:9', '1K', ' '));
    expect($exception)->toBeInstanceOf(GeminiInvalidRequest::class)
        ->and($exception->errorCode)->toBe('invalid_model');
});

it('refuses a response body above 20 MB', function (): void {
    VisualFakes::fakeApi(fn (): mixed => Http::response(str_repeat('x', GeminiImageClient::MAX_RESPONSE_BYTES + 1)));

    $exception = geminiFailure(fn () => gemini()->generate('A red elevator', '16:9'));

    expect($exception)->toBeInstanceOf(GeminiInvalidResponse::class)
        ->and($exception->getMessage())->toContain('the maximum is 20971520');
});

it('refuses an image larger than 4096 px, before decoding it', function (): void {
    VisualFakes::fakeApi(fn (): mixed => VisualFakes::outputImage(VisualFakes::png(4097, 2)));

    $exception = geminiFailure(fn () => gemini()->generate('A red elevator', '16:9'));

    expect($exception)->toBeInstanceOf(GeminiInvalidResponse::class)
        ->and($exception->getMessage())->toContain('4097×2 px; the maximum is 4096 px per side');
});

it('checks the aspect ratio within 2 %', function (int $width, int $height, string $aspect, bool $accepted): void {
    VisualFakes::fakeApi(fn (): mixed => VisualFakes::outputImage(VisualFakes::png($width, $height)));

    if ($accepted) {
        expect(gemini()->generate('A red elevator', $aspect)->width)->toBe($width);

        return;
    }

    expect(geminiFailure(fn () => gemini()->generate('A red elevator', $aspect)))
        ->toBeInstanceOf(GeminiInvalidResponse::class);
})->with([
    '1K 16:9 (1376×768, 0.8 % off)' => [1376, 768, '16:9', true],
    '1K 9:16 (768×1376)' => [768, 1376, '9:16', true],
    'square for 16:9' => [32, 32, '16:9', false],
    'landscape for 9:16' => [32, 18, '9:16', false],
    '3 % off' => [1440, 785, '16:9', false],
]);

it('reads the RetryInfo delay of the error body, and takes the larger of it and Retry-After', function (array $details, array $headers, ?int $expected): void {
    VisualFakes::fakeApi(fn (): mixed => Http::response(['error' => ['status' => 'RESOURCE_EXHAUSTED', 'details' => $details]], 429, $headers));

    expect(geminiFailure(fn () => gemini()->generate('A red elevator', '16:9'))->retryAfterSeconds)->toBe($expected);
})->with([
    'retryDelay only' => [[['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => '30s']], [], 30],
    'fraction rounds up' => [[['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => '1.5s']], [], 2],
    'seconds object' => [[['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => ['seconds' => 3, 'nanos' => 0]]], [], 3],
    'header larger' => [[['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => '5s']], ['Retry-After' => '12'], 12],
    'retryDelay larger' => [[['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => '20s']], ['Retry-After' => '7'], 20],
    'other detail type ignored' => [[['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'retryDelay' => '20s']], [], null],
    'unreadable delay' => [[['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => 'soon']], [], null],
]);

it('sends the thinking level only when one is configured or given', function (): void {
    VisualFakes::fakeApi();

    gemini()->generate('A red elevator', '16:9');
    Http::assertSent(fn (Request $request): bool => ! array_key_exists('generation_config', $request->data()));

    config()->set('pipeline.visuals.thinking_level', 'minimal');
    gemini()->generate('A red elevator', '16:9');
    Http::assertSent(fn (Request $request): bool => ($request->data()['generation_config'] ?? null) === ['thinking_level' => 'minimal']);

    gemini()->generate('A red elevator', '16:9', '1K', null, 'high');
    Http::assertSent(fn (Request $request): bool => ($request->data()['generation_config'] ?? null) === ['thinking_level' => 'high']);
});

it('refuses an unknown thinking level before calling', function (): void {
    VisualFakes::fakeApi();

    $exception = geminiFailure(fn () => gemini()->generate('A red elevator', '16:9', '1K', null, 'none'));

    expect($exception)->toBeInstanceOf(GeminiInvalidRequest::class);
    Http::assertNothingSent();
});
