<?php

declare(strict_types=1);

use App\Domain\Visuals\Gemini\GeminiAuthFailed;
use App\Domain\Visuals\Gemini\GeminiException;
use App\Domain\Visuals\Gemini\GeminiInvalidRequest;
use App\Domain\Visuals\Gemini\GeminiInvalidResponse;
use App\Domain\Visuals\Gemini\GeminiRateLimited;
use App\Domain\Visuals\Gemini\GeminiServerError;
use App\Domain\Visuals\Gemini\GeminiVideoClient;
use App\Domain\Visuals\Gemini\Video\ContentLengthGuard;
use App\Domain\Visuals\Gemini\Video\GeminiVideoBlocked;
use App\Domain\Visuals\Gemini\Video\GeminiVideoTimedOut;
use App\Domain\Visuals\Gemini\Video\ReferenceImage;
use App\Domain\Visuals\Gemini\Video\VideoFailureContext;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response as PsrResponse;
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

/**
 * Fakes a `delivery: uri` answer whose file is ACTIVE at once, and the download answers in order (a response, or a
 * closure `(Request, array $options)`; the last one is used again when the list runs out).
 *
 * @param  list<mixed>  $downloads
 * @param  array<string, mixed>|null  $answer  the interaction answer
 */
function fakeOmniDownloads(array $downloads, ?array $answer = null): void
{
    $reads = 0;

    Http::fake(function (Request $request, array $options) use ($downloads, $answer, &$reads): mixed {
        $url = $request->url();

        if ($url === OmniFakes::INTERACTIONS) {
            return Http::response($answer ?? OmniFakes::uri('abc123', null, OmniFakes::usage()));
        }

        if ($url === OmniFakes::BASE.'/v1beta/files/abc123') {
            return Http::response(['name' => 'files/abc123', 'state' => 'ACTIVE']);
        }

        if (str_contains($url, ':download')) {
            $next = $downloads[min($reads++, count($downloads) - 1)];

            return $next instanceof Closure ? $next($request, $options) : $next;
        }

        throw new RuntimeException("Unexpected request to {$url}");
    });
}

/**
 * @return list<string>
 */
function omniDownloadUrls(): array
{
    return array_values(array_map(
        fn (array $pair): string => $pair[0]->url(),
        Http::recorded(fn (Request $request): bool => str_contains($request->url(), ':download'))->all(),
    ));
}

it('retries the download on 503, 429 (honouring Retry-After) and connection errors', function (): void {
    fakeOmniDownloads([
        Http::response([], 503),
        Http::response([], 429, ['Retry-After' => '12']),
        fn (Request $request) => throw new ConnectException('boom key='.OMNI_TEST_KEY, $request->toPsrRequest()),
        Http::response(OmniFakes::mp4(), 200),
    ]);

    $video = omni()->generate('A clip', delivery: 'uri');

    expect($video->isMp4())->toBeTrue()
        ->and(omniDownloadUrls())->toHaveCount(4);
    Sleep::assertSequence([Sleep::for(5)->seconds(), Sleep::for(12)->seconds(), Sleep::for(5)->seconds()]);
});

it('gives up after 3 retries and carries the file id, the usage and the answer without media', function (): void {
    fakeOmniDownloads([Http::response([], 503), Http::response([], 503), Http::response([], 503), Http::response([], 503), Http::response(OmniFakes::mp4())]);

    $exception = omniFailure(fn () => omni()->generate('A clip', omniReferences(), delivery: 'uri'));
    $context = VideoFailureContext::of($exception);

    expect($exception)->toBeInstanceOf(GeminiServerError::class)
        ->and($exception->status)->toBe(503)
        ->and(omniDownloadUrls())->toHaveCount(4)
        ->and($context)->not->toBeNull()
        ->and($context?->fileId)->toBe('abc123')
        ->and($context?->usage?->videoOutputTokens)->toBe(46336)
        ->and($context?->response)->toHaveKey('steps');
    Sleep::assertSleptTimes(3);
});

it('does not retry a download refused for good', function (): void {
    fakeOmniDownloads([Http::response(['error' => ['message' => 'no', 'status' => 'PERMISSION_DENIED']], 403)]);

    $exception = omniFailure(fn () => omni()->generate('A clip', delivery: 'uri'));

    expect($exception)->toBeInstanceOf(GeminiAuthFailed::class)
        ->and(VideoFailureContext::of($exception)?->fileId)->toBe('abc123')
        ->and(omniDownloadUrls())->toHaveCount(1);
    Sleep::assertNeverSlept();
});

it('shares one deadline between the polling and the download', function (): void {
    config()->set('pipeline.character.omni_timeout_seconds', 20);
    fakeOmniDownloads([Http::response([], 503, ['Retry-After' => '30']), Http::response(OmniFakes::mp4())]);

    $exception = omniFailure(fn () => omni()->generate('A clip', delivery: 'uri'));

    // The wait asked for (30 s) is cut to what is left of the 20 s; then nothing is left, so the last error is final.
    expect($exception)->toBeInstanceOf(GeminiServerError::class)
        ->and(omniDownloadUrls())->toHaveCount(1);
    Sleep::assertSequence([Sleep::for(20)->seconds()]);
});

it('does not start the download when the polling used the whole deadline', function (): void {
    config()->set('pipeline.character.omni_timeout_seconds', 10);
    $reads = 0;
    Http::fake(function (Request $request) use (&$reads): mixed {
        return match (true) {
            $request->url() === OmniFakes::INTERACTIONS => Http::response(OmniFakes::uri('abc123', null, OmniFakes::usage())),
            $request->url() === OmniFakes::BASE.'/v1beta/files/abc123' => Http::response(['state' => ++$reads < 3 ? 'PROCESSING' : 'ACTIVE']),
            default => throw new RuntimeException($request->url()),
        };
    });

    $exception = omniFailure(fn () => omni()->generate('A clip', delivery: 'uri'));

    expect($exception)->toBeInstanceOf(GeminiVideoTimedOut::class)
        ->and($exception->getMessage())->toContain('ACTIVE, download not started')
        ->and(VideoFailureContext::of($exception)?->fileId)->toBe('abc123');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), ':download'));
});

it('streams the download through a temporary file and removes it', function (): void {
    $before = glob(sys_get_temp_dir().'/omni-clip-*') ?: [];
    fakeOmniDownloads([Http::response(OmniFakes::mp4(3000))]);

    $ok = omni()->generate('A clip', delivery: 'uri');
    fakeOmniDownloads([Http::response('', 200)]);
    $empty = omniFailure(fn () => omni()->generate('A clip', delivery: 'uri'));

    expect(strlen($ok->bytes))->toBe(3000)
        ->and($empty->getMessage())->toContain('abc123 is empty')
        ->and(glob(sys_get_temp_dir().'/omni-clip-*') ?: [])->toBe($before);
});

it('uses the answer URI only when it is https on the configured host for this file', function (string $uri, bool $trusted): void {
    $default = OmniFakes::BASE.'/v1beta/files/abc123:download?alt=media';

    expect(omni()->downloadUrl('abc123', $uri))->toBe($trusted ? $uri : $default);
})->with([
    'plain' => [OmniFakes::BASE.'/v1beta/files/abc123:download?alt=media', true],
    'download prefix' => [OmniFakes::BASE.'/download/v1beta/files/abc123:download?alt=media', true],
    'extra query' => [OmniFakes::BASE.'/v1beta/files/abc123:download?alt=media&x=1', true],
    'other host' => ['https://files.example.net/v1beta/files/abc123:download?alt=media', false],
    'lookalike host' => ['https://generativelanguage.googleapis.com.evil.net/v1beta/files/abc123:download?alt=media', false],
    'http' => ['http://generativelanguage.googleapis.com/v1beta/files/abc123:download?alt=media', false],
    'credentials' => ['https://user@generativelanguage.googleapis.com/v1beta/files/abc123:download?alt=media', false],
    'other port' => ['https://generativelanguage.googleapis.com:8443/v1beta/files/abc123:download?alt=media', false],
    'other file' => [OmniFakes::BASE.'/v1beta/files/zzz:download?alt=media', false],
    'no alt=media' => [OmniFakes::BASE.'/v1beta/files/abc123:download', false],
    'fragment' => [OmniFakes::BASE.'/v1beta/files/abc123:download?alt=media#x', false],
    'metadata only' => [OmniFakes::BASE.'/v1beta/files/abc123', false],
    'other path' => [OmniFakes::BASE.'/evil/files/abc123:download?alt=media', false],
]);

it('downloads from the exact answer URI when it is trusted', function (): void {
    $answer = OmniFakes::uri('abc123', null, OmniFakes::usage());
    $answer['steps'][0]['content'][0]['uri'] = OmniFakes::BASE.'/download/v1beta/files/abc123:download?alt=media';
    fakeOmniDownloads([Http::response(OmniFakes::mp4())], $answer);

    omni()->generate('A clip', delivery: 'uri');

    expect(omniDownloadUrls())->toBe([OmniFakes::BASE.'/download/v1beta/files/abc123:download?alt=media']);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), ':download')
        && $request->header('x-goog-api-key') === [OMNI_TEST_KEY]);
});

it('refuses a download announcing more than the cap before reading it', function (): void {
    config()->set('pipeline.character.omni_max_video_bytes', 1000);
    fakeOmniDownloads([Http::response(OmniFakes::mp4(500), 200, ['Content-Length' => '5000'])]);

    $exception = omniFailure(fn () => omni()->generate('A clip', delivery: 'uri'));

    expect($exception)->toBeInstanceOf(GeminiInvalidResponse::class)
        ->and($exception->getMessage())->toContain('announces 5000 bytes (Content-Length); the maximum is 1000')
        ->and($exception->isRetryable())->toBeFalse()
        ->and(VideoFailureContext::of($exception)?->fileId)->toBe('abc123');
    Sleep::assertNeverSlept();
});

it('maps an abort by on_headers to the size error, not to a connection error', function (): void {
    config()->set('pipeline.character.omni_max_video_bytes', 1000);
    fakeOmniDownloads([function (Request $request, array $options) {
        try {
            $options['on_headers'](new PsrResponse(200, ['Content-Length' => '5000']));
        } catch (RuntimeException) {
            // what Guzzle does: the transfer is aborted
        }

        throw new ConnectException('aborted', $request->toPsrRequest());
    }]);

    $exception = omniFailure(fn () => omni()->generate('A clip', delivery: 'uri'));

    expect($exception)->toBeInstanceOf(GeminiInvalidResponse::class)
        ->and($exception->getMessage())->toContain('announces 5000 bytes')
        ->and(omniDownloadUrls())->toHaveCount(1);
    Sleep::assertNeverSlept();
});

it('refuses a downloaded file above the cap when no length was announced', function (): void {
    config()->set('pipeline.character.omni_max_video_bytes', 1000);
    fakeOmniDownloads([Http::response(OmniFakes::mp4(1500))]);

    $exception = omniFailure(fn () => omni()->generate('A clip', delivery: 'uri'));

    expect($exception)->toBeInstanceOf(GeminiInvalidResponse::class)
        ->and($exception->getMessage())->toContain('has 1500 bytes; the maximum is 1000');
});

it('refuses an inline video above the cap, with the usage it billed', function (): void {
    config()->set('pipeline.character.omni_max_video_bytes', 1000);
    OmniFakes::fakeInteraction(Http::response(OmniFakes::inline(OmniFakes::mp4(2000), OmniFakes::usage())));

    $exception = omniFailure(fn () => omni()->generate('A clip'));

    expect($exception)->toBeInstanceOf(GeminiInvalidResponse::class)
        ->and($exception->getMessage())->toContain('the video has 2000 bytes; the maximum is 1000.')
        ->and(VideoFailureContext::of($exception)?->usage?->videoOutputTokens)->toBe(46336);
});

it('refuses an interaction answer above the cap by its announced or real size', function (array $headers, int $cap): void {
    config()->set('pipeline.character.omni_max_response_bytes', $cap);
    OmniFakes::fakeInteraction(Http::response(OmniFakes::inline(OmniFakes::mp4(2000)), 200, $headers));

    $exception = omniFailure(fn () => omni()->generate('A clip'));
    $context = VideoFailureContext::of($exception);

    expect($exception)->toBeInstanceOf(GeminiInvalidResponse::class)
        ->and($exception->isRetryable())->toBeFalse()
        ->and($context)->not->toBeNull()
        ->and($context?->usage)->toBeNull()
        ->and($context?->response)->toBe([]);
})->with([
    'announced' => [['Content-Length' => '99999999999'], 72 * 1024 * 1024],
    'real size' => [[], 500],
]);

it('guards by Content-Length', function (): void {
    $guard = new ContentLengthGuard(100);

    $guard(new PsrResponse(200, ['Content-Length' => '100']));
    $guard(new PsrResponse(200));
    $guard(new PsrResponse(200, ['Content-Length' => 'abc']));
    expect($guard->tripped())->toBeNull();

    expect(fn () => $guard(new PsrResponse(200, ['Content-Length' => '101'])))->toThrow(RuntimeException::class)
        ->and($guard->tripped())->toBe(101);
});

it('attaches the usage, the file id and the answer without media to every failure after a 2xx', function (array $answer, ?int $videoTokens): void {
    OmniFakes::fakeInteraction(Http::response($answer));

    $exception = omniFailure(fn () => omni()->generate('A clip', omniReferences()));
    $context = VideoFailureContext::of($exception);

    expect($context)->not->toBeNull()
        ->and($context?->usage?->videoOutputTokens)->toBe($videoTokens)
        ->and($context?->response['id'] ?? null)->not->toBeNull()
        ->and(json_encode($context?->response))->not->toContain('%%%');
})->with([
    'bad base64 with usage' => fn (): array => [
        (function (): array {
            $answer = OmniFakes::inline(usage: OmniFakes::usage());
            $answer['steps'][2]['content'][0]['data'] = '%%%';

            return $answer;
        })(),
        46336,
    ],
    'bad base64 without usage' => fn (): array => [
        (function (): array {
            $answer = OmniFakes::inline();
            $answer['steps'][2]['content'][0]['data'] = '%%%';

            return $answer;
        })(),
        null,
    ],
    'refusal' => fn (): array => [OmniFakes::refusal('No.', ['total_input_tokens' => 10, 'total_output_tokens' => 15]), 15],
    'no video, no text' => fn (): array => [['id' => 'x', 'status' => 'completed', 'steps' => [], 'usage' => ['total_input_tokens' => 7]], 0],
]);

it('has no context when Google never answered with a 2xx', function (): void {
    OmniFakes::fakeInteraction(Http::response(['error' => ['message' => 'bad', 'status' => 'X']], 400));
    $http = omniFailure(fn () => omni()->generate('A clip'));

    Http::fake([OmniFakes::INTERACTIONS => Http::failedConnection('cURL error 28: Operation timed out')]);
    $timeout = omniFailure(fn () => omni()->generate('A clip'));

    expect(VideoFailureContext::of($http))->toBeNull()
        ->and(VideoFailureContext::of($timeout))->toBeNull();
});

it('says in pt_BR that a still-running interaction is not supported and may have been billed', function (string $status): void {
    OmniFakes::fakeInteraction(Http::response(['id' => 'v1_running', 'status' => $status]));

    $exception = omniFailure(fn () => omni()->generate('A clip'));

    expect($exception)->toBeInstanceOf(GeminiInvalidResponse::class)
        ->and($exception->isRetryable())->toBeFalse()
        ->and($exception->getMessage())->toContain("«{$status}»", 'v1_running', 'resposta síncrona', 'pode ter sido cobrado')
        ->and(VideoFailureContext::of($exception))->not->toBeNull();
    Http::assertSentCount(1);
})->with(['in_progress', 'queued']);
