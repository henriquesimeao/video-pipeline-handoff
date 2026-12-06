<?php

declare(strict_types=1);

use App\Domain\Visuals\Gemini\GeminiAuthFailed;
use App\Domain\Visuals\Gemini\GeminiException;
use App\Domain\Visuals\Gemini\GeminiInvalidRequest;
use App\Domain\Visuals\Gemini\GeminiInvalidResponse;
use App\Domain\Visuals\Gemini\GeminiRateLimited;
use App\Domain\Visuals\Gemini\GeminiServerError;
use App\Domain\Visuals\Gemini\GeminiVideoClient;
use App\Domain\Visuals\Gemini\Video\GeminiVideoBlocked;
use App\Domain\Visuals\Gemini\Video\GeminiVideoTimedOut;
use App\Domain\Visuals\Gemini\Video\ReferenceImage;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\Support\CharacterFixtures;
use Tests\Support\OmniFakes;

const OMNI_TEST_KEY = 'AIzaSy-omni-secret-key-456';

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake(syncWithCarbon: true);
    config()->set('services.gemini.key', OMNI_TEST_KEY);
    config()->set('pipeline.character.omni_timeout_seconds', 600);
    config()->set('pipeline.character.omni_poll_seconds', 5);
});

function omni(): GeminiVideoClient
{
    return app(GeminiVideoClient::class);
}

/**
 * @return list<ReferenceImage>
 */
function omniReferences(): array
{
    return [
        ReferenceImage::fromBytes(CharacterFixtures::png(32, 18, 1), 'sheet'),
        ReferenceImage::fromBytes(CharacterFixtures::jpeg(32, 18, 2), 'set'),
    ];
}

function omniFailure(Closure $call): GeminiException
{
    try {
        $call();
    } catch (GeminiException $exception) {
        return $exception;
    }

    throw new RuntimeException('No GeminiException was thrown.');
}

/**
 * Fakes a `delivery: uri` answer, the file status reads (in order, the last one repeated) and the download.
 *
 * @param  list<mixed>  $states  each a state string or a response
 */
function fakeOmniUri(array $states, ?string $host = null, string $bytes = ''): void
{
    $reads = 0;

    Http::fake(function (Request $request) use ($states, $host, $bytes, &$reads): mixed {
        $url = $request->url();

        if ($url === OmniFakes::INTERACTIONS) {
            return Http::response(OmniFakes::uri('abc123', $host, OmniFakes::usage()));
        }

        if ($url === OmniFakes::BASE.'/v1beta/files/abc123') {
            $state = $states[min($reads++, count($states) - 1)];

            return is_string($state) ? Http::response(['name' => 'files/abc123', 'state' => $state]) : $state;
        }

        if ($url === OmniFakes::BASE.'/v1beta/files/abc123:download?alt=media') {
            return Http::response($bytes !== '' ? $bytes : OmniFakes::mp4(), 200, ['Content-Type' => 'video/mp4']);
        }

        throw new RuntimeException("Unexpected request to {$url}");
    });
}

it('posts the references in order, then the prompt, with the response format and store false', function (): void {
    OmniFakes::fakeInteraction(Http::response(OmniFakes::inline(usage: OmniFakes::usage())));
    $references = omniReferences();

    omni()->generate('Professor points at the counterweight', $references, 8, '720p', '16:9');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === OmniFakes::INTERACTIONS
        && $request->header('x-goog-api-key') === [OMNI_TEST_KEY]
        && $request->header('Api-Revision') === ['2026-05-20']
        && $request->data() === [
            'model' => 'gemini-omni-1.2-flash',
            'input' => [
                ['type' => 'image', 'data' => base64_encode($references[0]->bytes), 'mime_type' => 'image/png'],
                ['type' => 'image', 'data' => base64_encode($references[1]->bytes), 'mime_type' => 'image/jpeg'],
                ['type' => 'text', 'text' => 'Professor points at the counterweight'],
            ],
            'response_format' => ['type' => 'video', 'duration' => '8s', 'resolution' => '720p', 'aspect_ratio' => '16:9'],
            'store' => false,
        ]);
    expect(OmniFakes::interactionRequests()[0]->body())->not->toContain(OMNI_TEST_KEY);
});

it('uses the configured model, or the one given', function (): void {
    config()->set('pipeline.character.omni_model', 'gemini-omni-9-flash');
    OmniFakes::fakeInteraction(Http::response(OmniFakes::inline()));

    omni()->generate('A clip', [], 3, '360p', '9:16');
    omni()->generate('A clip', [], 3, '360p', '9:16', 'gemini-omni-1.1-flash');

    $requests = OmniFakes::interactionRequests();
    expect($requests[0]['model'])->toBe('gemini-omni-9-flash')
        ->and($requests[1]['model'])->toBe('gemini-omni-1.1-flash')
        ->and($requests[0]['response_format'])->toBe(['type' => 'video', 'duration' => '3s', 'resolution' => '360p', 'aspect_ratio' => '9:16']);
});

it('decodes an inline video with its usage, id and a summary without the media bytes', function (): void {
    $bytes = OmniFakes::mp4(8000);
    OmniFakes::fakeInteraction(Http::response(OmniFakes::inline($bytes, OmniFakes::usage(input: 2400, video: 46336, text: 12, thought: 300))));
    Log::spy();
    $references = omniReferences();

    $video = omni()->generate('A clip', $references, 8, '720p', '16:9');

    expect($video->bytes)->toBe($bytes)
        ->and($video->mimeType)->toBe('video/mp4')
        ->and($video->isMp4())->toBeTrue()
        ->and($video->extension())->toBe('mp4')
        ->and($video->interactionId)->toBe('v1_interaction-1')
        ->and($video->delivery)->toBe('inline')
        ->and($video->fileUri)->toBeNull()
        ->and($video->usage->toArray())->toMatchArray([
            'input_tokens' => 2400,
            'video_output_tokens' => 46336,
            'text_output_tokens' => 312,
            'thought_tokens' => 300,
            'estimated' => false,
        ])
        ->and($video->responseShape)->toContain('steps[thought]', 'steps[model_output].content[video]', 'steps[model_output].content[video].data', 'status=completed', 'usage')
        ->and(json_encode($video->response))->not->toContain(base64_encode($bytes))
        ->and(data_get($video->response, 'steps.2.content.0.data'))->toBe(sprintf('[%d base64 characters omitted]', strlen(base64_encode($bytes))))
        ->and($video->request['input'][0])->toBe([
            'type' => 'image', 'mime_type' => 'image/png', 'label' => 'sheet', 'width' => 32, 'height' => 18,
            'bytes' => strlen($references[0]->bytes), 'sha256' => hash('sha256', $references[0]->bytes),
        ])
        ->and(json_encode($video->request))->not->toContain(base64_encode($references[0]->bytes));

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'Gemini Omni answered.'
        && in_array('output_tokens_by_modality[video]', $context['usage_shape'], true))->once();
});

it('reads the SDK-style output_video too', function (): void {
    OmniFakes::fakeInteraction(Http::response([
        'id' => 'v1_sdk',
        'output_video' => ['data' => base64_encode(OmniFakes::mp4()), 'mime_type' => 'video/mp4'],
    ]));

    $video = omni()->generate('A clip');

    expect($video->isMp4())->toBeTrue()
        ->and($video->responseShape)->toContain('output_video', 'output_video.data')
        ->and($video->usage->estimated)->toBeTrue()
        ->and($video->usage->videoOutputTokens)->toBe(8 * 5792);
});

it('with uri delivery sends store true, polls the file until ACTIVE every 5 s and downloads it', function (): void {
    $bytes = OmniFakes::mp4(9000);
    fakeOmniUri(['PROCESSING', 'PROCESSING', 'ACTIVE'], bytes: $bytes);

    $video = omni()->generate('A clip', [], 8, '720p', '16:9', null, 'uri');

    expect($video->bytes)->toBe($bytes)
        ->and($video->delivery)->toBe('uri')
        ->and($video->filePolls)->toBe(3)
        ->and($video->fileUri)->toBe(OmniFakes::BASE.'/v1beta/files/abc123:download?alt=media')
        ->and($video->usage->videoOutputTokens)->toBe(46336);
    expect(OmniFakes::interactionRequests()[0]['store'])->toBeTrue()
        ->and(OmniFakes::interactionRequests()[0]['response_format']['delivery'])->toBe('uri');
    Sleep::assertSequence([Sleep::for(5)->seconds(), Sleep::for(5)->seconds()]);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), ':download?alt=media')
        && $request->header('x-goog-api-key') === [OMNI_TEST_KEY]);
});

it('never sends the key to a host named in the answer: only the file id is used', function (): void {
    fakeOmniUri(['ACTIVE'], host: 'https://files.example.net');

    $video = omni()->generate('A clip', delivery: 'uri');

    expect($video->isMp4())->toBeTrue();
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'example.net'));
});

it('keeps polling through retryable errors', function (): void {
    fakeOmniUri([Http::response([], 503), Http::response([], 429), 'ACTIVE']);

    expect(omni()->generate('A clip', delivery: 'uri')->filePolls)->toBe(3);
});

it('stops polling on a non-retryable error', function (): void {
    fakeOmniUri([Http::response(['error' => ['message' => 'nope', 'status' => 'PERMISSION_DENIED']], 403)]);

    expect(omniFailure(fn () => omni()->generate('A clip', delivery: 'uri')))->toBeInstanceOf(GeminiAuthFailed::class);
});

it('fails when the file processing fails', function (): void {
    fakeOmniUri(['PROCESSING', 'FAILED']);

    $exception = omniFailure(fn () => omni()->generate('A clip', delivery: 'uri'));

    expect($exception)->toBeInstanceOf(GeminiInvalidResponse::class)
        ->and($exception->getMessage())->toContain('abc123 failed processing')
        ->and($exception->isRetryable())->toBeFalse();
});

it('times out when the file is not ACTIVE within the limit, naming the file', function (): void {
    config()->set('pipeline.character.omni_timeout_seconds', 20);
    fakeOmniUri(['PROCESSING']);

    $exception = omniFailure(fn () => omni()->generate('A clip', delivery: 'uri'));

    expect($exception)->toBeInstanceOf(GeminiVideoTimedOut::class)
        ->and($exception->errorCode)->toBe('file_timeout')
        ->and($exception->fileId)->toBe('abc123')
        ->and($exception->getMessage())->toContain('last state: PROCESSING')
        ->and($exception->isRetryable())->toBeFalse();
    Sleep::assertSleptTimes(4);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), ':download'));
});

it('maps a request timeout without the original message', function (): void {
    Http::fake([OmniFakes::INTERACTIONS => Http::failedConnection('cURL error 28: Operation timed out key='.OMNI_TEST_KEY)]);

    $timeout = omniFailure(fn () => omni()->generate('A clip'));

    expect($timeout)->toBeInstanceOf(GeminiVideoTimedOut::class)
        ->and($timeout->errorCode)->toBe('request_timeout')
        ->and($timeout->getMessage())->toContain('600 s')
        ->and($timeout->isRetryable())->toBeFalse()
        ->and($timeout->getPrevious())->toBeNull()
        ->and((string) $timeout)->not->toContain(OMNI_TEST_KEY);
});

it('maps a connection error without the original message', function (): void {
    Http::fake([OmniFakes::INTERACTIONS => Http::failedConnection('Could not resolve host key='.OMNI_TEST_KEY)]);

    $connection = omniFailure(fn () => omni()->generate('A clip'));

    expect($connection)->toBeInstanceOf(GeminiServerError::class)
        ->and($connection->errorCode)->toBe('connection_failed')
        ->and($connection->getPrevious())->toBeNull()
        ->and((string) $connection)->not->toContain(OMNI_TEST_KEY);
});

it('maps HTTP errors like the image client', function (int $status, string $class): void {
    OmniFakes::fakeInteraction(Http::response(['error' => ['code' => $status, 'message' => 'bad', 'status' => 'X']], $status));

    $exception = omniFailure(fn () => omni()->generate('A clip'));

    expect($exception)->toBeInstanceOf($class)
        ->and($exception->status)->toBe($status);
})->with([
    '400' => [400, GeminiInvalidRequest::class],
    '401' => [401, GeminiAuthFailed::class],
    '429' => [429, GeminiRateLimited::class],
    '500' => [500, GeminiServerError::class],
]);

it('reports a refusal with its usage', function (): void {
    OmniFakes::fakeInteraction(Http::response(OmniFakes::refusal('The prompt was blocked.', ['total_input_tokens' => 2000, 'total_output_tokens' => 15])));

    $exception = omniFailure(fn () => omni()->generate('A clip', omniReferences()));

    expect($exception)->toBeInstanceOf(GeminiVideoBlocked::class)
        ->and($exception->refusal)->toBe('The prompt was blocked.')
        ->and($exception->isRetryable())->toBeFalse()
        ->and($exception->videoUsage?->videoOutputTokens)->toBe(15)
        ->and($exception->videoUsage?->inputTokens)->toBe(2000);
});

it('refuses unusable answers', function (array $answer, string $message): void {
    OmniFakes::fakeInteraction(Http::response($answer));

    $exception = omniFailure(fn () => omni()->generate('A clip'));

    expect($exception)->toBeInstanceOf(GeminiInvalidResponse::class)
        ->and($exception->getMessage())->toContain($message)
        ->and($exception->isRetryable())->toBeFalse();
})->with([
    'no video, no text' => [['id' => 'x', 'status' => 'completed', 'steps' => []], 'no video and no text'],
    'still running' => [['id' => 'x', 'status' => 'in_progress'], '«in_progress»'],
    'bad base64' => [['steps' => [['type' => 'model_output', 'content' => [['type' => 'video', 'data' => '%%%']]]]], 'not valid base64'],
    'uri without a file' => [['steps' => [['type' => 'model_output', 'content' => [['type' => 'video', 'uri' => 'https://example.net/video.mp4']]]]], 'does not name a Gemini file'],
]);

it('never shows the key, even when an error echoes it', function (): void {
    OmniFakes::fakeInteraction(Http::response(['error' => ['message' => 'API key '.OMNI_TEST_KEY.' not valid', 'status' => 'INVALID_ARGUMENT']], 400));

    $exception = omniFailure(fn () => omni()->generate('A clip'));

    expect((string) $exception)->not->toContain(OMNI_TEST_KEY)
        ->and($exception->getTraceAsString())->not->toContain(OMNI_TEST_KEY)
        ->and($exception->getMessage())->toContain('[redacted]');
});

it('refuses invalid parameters before calling', function (array $arguments, ?string $key, string $class, string $code): void {
    config()->set('services.gemini.key', $key);
    Http::fake();

    $exception = omniFailure(fn () => omni()->generate(...['prompt' => 'A clip', ...$arguments]));

    expect($exception)->toBeInstanceOf($class)
        ->and($exception->errorCode)->toBe($code);
    Http::assertNothingSent();
})->with([
    'no key' => [[], null, GeminiAuthFailed::class, 'missing_api_key'],
    'empty prompt' => [['prompt' => ' '], OMNI_TEST_KEY, GeminiInvalidRequest::class, 'empty_prompt'],
    '2 s' => [['durationSeconds' => 2], OMNI_TEST_KEY, GeminiInvalidRequest::class, 'invalid_duration'],
    '16 s' => [['durationSeconds' => 16], OMNI_TEST_KEY, GeminiInvalidRequest::class, 'invalid_duration'],
    '4k' => [['resolution' => '4k'], OMNI_TEST_KEY, GeminiInvalidRequest::class, 'invalid_resolution'],
    '1:1' => [['aspectRatio' => '1:1'], OMNI_TEST_KEY, GeminiInvalidRequest::class, 'invalid_aspect_ratio'],
    'delivery' => [['delivery' => 'gcs'], OMNI_TEST_KEY, GeminiInvalidRequest::class, 'invalid_delivery'],
    'empty model' => [['model' => ' '], OMNI_TEST_KEY, GeminiInvalidRequest::class, 'invalid_model'],
    '7 references' => [['references' => array_fill(0, 7, ReferenceImage::fromBytes(CharacterFixtures::png(), 'x'))], OMNI_TEST_KEY, GeminiInvalidRequest::class, 'too_many_references'],
]);

it('refuses a request above 20 MB before calling', function (): void {
    Http::fake();
    $big = ReferenceImage::fromBytes(CharacterFixtures::png().str_repeat("\x00", 3 * 1024 * 1024), 'big');

    $exception = omniFailure(fn () => omni()->generate('A clip', array_fill(0, 6, $big)));

    expect($exception->errorCode)->toBe('request_too_large');
    Http::assertNothingSent();
});

it('extracts the file id of a Gemini file URI', function (string $uri, ?string $id): void {
    expect(GeminiVideoClient::fileId($uri))->toBe($id);
})->with([
    'download URI' => ['https://generativelanguage.googleapis.com/v1beta/files/abc-123:download?alt=media', 'abc-123'],
    'name' => ['files/xyz', 'xyz'],
    'plain URI' => ['https://generativelanguage.googleapis.com/v1beta/files/q9', 'q9'],
    'no file' => ['https://example.net/video.mp4', null],
    'traversal' => ['https://x/v1beta/files/../secret', null],
]);

it('refuses reference images that are not PNG, JPEG or WebP', function (): void {
    ReferenceImage::fromBytes('GIF89a not really', 'gif');
})->throws(InvalidArgumentException::class);
