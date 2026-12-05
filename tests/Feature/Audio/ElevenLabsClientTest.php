<?php

declare(strict_types=1);

use App\Domain\Audio\ElevenLabs\Alignment;
use App\Domain\Audio\ElevenLabs\ElevenLabsAuthFailed;
use App\Domain\Audio\ElevenLabs\ElevenLabsClient;
use App\Domain\Audio\ElevenLabs\ElevenLabsException;
use App\Domain\Audio\ElevenLabs\ElevenLabsInsufficientCredits;
use App\Domain\Audio\ElevenLabs\ElevenLabsInvalidRequest;
use App\Domain\Audio\ElevenLabs\ElevenLabsRateLimited;
use App\Domain\Audio\ElevenLabs\ElevenLabsServerError;
use App\Domain\Audio\ElevenLabs\TtsRequest;
use App\Domain\Audio\ElevenLabs\TtsResult;
use App\Domain\Audio\Wav;
use App\Models\Voice;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const TEST_ELEVENLABS_KEY = 'sk_test_secret_key_123';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('services.elevenlabs.key', TEST_ELEVENLABS_KEY);
});

function elevenLabs(): ElevenLabsClient
{
    return app(ElevenLabsClient::class);
}

function sceneRequest(string $narration = 'Olá, elevador! Why?'): TtsRequest
{
    $voice = Voice::factory()->make([
        'provider_voice_id' => 'voice_abc',
        'model_id' => 'eleven_multilingual_v2',
        'language' => 'pt-BR',
        'settings' => ['stability' => 0.5],
    ]);

    return TtsRequest::forScene($voice, 's001', $narration, null, 'Before.', 'After.', ['req_prev']);
}

/**
 * @param  list<string>  $characters
 * @return array<string, list<mixed>>
 */
function alignmentPayload(array $characters): array
{
    $starts = array_map(static fn (int $i): float => $i * 0.05, array_keys($characters));

    return [
        'characters' => $characters,
        'character_start_times_seconds' => $starts,
        'character_end_times_seconds' => array_map(static fn (float $s): float => $s + 0.05, $starts),
    ];
}

it('calls with-timestamps with the key, pcm_44100 and the request body, and decodes the result', function (): void {
    $pcm = str_repeat(pack('v', 1234), 44_100);
    $characters = mb_str_split('Olá, elevador! Why?');

    Http::fake([
        'api.elevenlabs.io/v1/text-to-speech/*' => Http::response([
            'audio_base64' => base64_encode($pcm),
            'alignment' => alignmentPayload($characters),
            'normalized_alignment' => alignmentPayload(mb_str_split('Olá, elevador! Why?')),
        ], 200, ['request-id' => 'req_new']),
    ]);

    $result = elevenLabs()->synthesize(sceneRequest());

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.elevenlabs.io/v1/text-to-speech/voice_abc/with-timestamps?output_format=pcm_44100'
        && $request->hasHeader('xi-api-key', TEST_ELEVENLABS_KEY)
        && $request->data() === [
            'text' => 'Olá, elevador! Why?',
            'model_id' => 'eleven_multilingual_v2',
            'voice_settings' => ['stability' => 0.5],
            'previous_text' => 'Before.',
            'next_text' => 'After.',
            'previous_request_ids' => ['req_prev'],
        ]);

    expect($result->pcm)->toBe($pcm)
        ->and($result->durationMs)->toBe(1000)
        ->and($result->sampleRate)->toBe(44_100)
        ->and($result->requestId)->toBe('req_new')
        ->and($result->billedCharacters)->toBe(19)
        ->and($result->alignment)->toBeInstanceOf(Alignment::class)
        ->and($result->alignment?->characterCount())->toBe(19)
        ->and($result->alignment?->text())->toBe('Olá, elevador! Why?')
        ->and($result->alignment?->startTimesSeconds[1])->toBe(0.05)
        ->and($result->alignment?->endSeconds())->toEqualWithDelta(0.95, 1e-9)
        ->and($result->normalizedAlignment)->toBeInstanceOf(Alignment::class);
});

it('accepts null, missing or malformed alignments and a missing request id', function (mixed $alignment): void {
    Http::fake([
        'api.elevenlabs.io/*' => Http::response(['audio_base64' => base64_encode("\0\0"), 'alignment' => $alignment]),
    ]);

    $result = elevenLabs()->synthesize(sceneRequest());

    expect($result->alignment)->toBeNull()
        ->and($result->normalizedAlignment)->toBeNull()
        ->and($result->requestId)->toBeNull()
        ->and($result->durationMs)->toBe(0);
})->with([
    'null' => [null],
    'lengths differ' => [['characters' => ['a', 'b'], 'character_start_times_seconds' => [0], 'character_end_times_seconds' => [0.1]]],
    'missing list' => [['characters' => ['a']]],
    'non-numeric time' => [['characters' => ['a'], 'character_start_times_seconds' => ['x'], 'character_end_times_seconds' => [0.1]]],
]);

it('treats a response without valid audio as a retryable server error', function (): void {
    Http::fake(['api.elevenlabs.io/*' => Http::response(['audio_base64' => '***not base64***'])]);

    expect(fn () => elevenLabs()->synthesize(sceneRequest()))
        ->toThrow(fn (ElevenLabsServerError $e) => expect([$e->errorCode, $e->isRetryable()])->toBe(['invalid_response', true]));
});

it('reads Retry-After of a 429 as seconds or an HTTP date', function (array $headers, ?int $expected): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00:00', 'UTC'));
    Http::fake(['api.elevenlabs.io/*' => Http::response(['detail' => ['code' => 'rate_limit_exceeded']], 429, $headers)]);

    expect(fn () => elevenLabs()->synthesize(sceneRequest()))
        ->toThrow(fn (ElevenLabsRateLimited $e) => expect($e->retryAfterSeconds)->toBe($expected));
})->with([
    'seconds' => [['Retry-After' => '7'], 7],
    'HTTP date' => [['Retry-After' => 'Sat, 05 Dec 2026 12:00:45 GMT'], 45],
    'date in the past' => [['Retry-After' => 'Sat, 05 Dec 2026 11:00:00 GMT'], 0],
    'unreadable' => [['Retry-After' => 'soon'], null],
    'absent' => [[], null],
]);

it('maps API errors to exceptions with status, code, request id and retryability', function (
    int $status, mixed $body, array $headers, string $class, ?string $code, ?string $requestId, bool $retryable,
): void {
    Http::fake(['api.elevenlabs.io/*' => Http::response($body, $status, $headers)]);

    try {
        elevenLabs()->synthesize(sceneRequest());
        $this->fail('Expected an ElevenLabsException');
    } catch (ElevenLabsException $exception) {
        expect($exception)->toBeInstanceOf($class)
            ->and($exception->status)->toBe($status)
            ->and($exception->errorCode)->toBe($code)
            ->and($exception->requestId)->toBe($requestId)
            ->and($exception->isRetryable())->toBe($retryable)
            ->and($exception->getMessage())->toContain("HTTP {$status}");
    }
})->with([
    '429 rate limit' => [429, ['detail' => ['type' => 'rate_limit', 'code' => 'rate_limit_exceeded', 'message' => 'Too many', 'request_id' => 'r429']], [], ElevenLabsRateLimited::class, 'rate_limit_exceeded', 'r429', true],
    '429 concurrency' => [429, ['detail' => ['code' => 'concurrent_limit_exceeded', 'message' => 'Busy']], ['request-id' => 'hdr'], ElevenLabsRateLimited::class, 'concurrent_limit_exceeded', 'hdr', true],
    '500' => [500, ['detail' => 'Internal error'], [], ElevenLabsServerError::class, null, null, true],
    '503 no body' => [503, '', [], ElevenLabsServerError::class, null, null, true],
    '402 credits' => [402, ['detail' => ['code' => 'insufficient_credits', 'message' => 'No credits']], [], ElevenLabsInsufficientCredits::class, 'insufficient_credits', null, false],
    '401 legacy quota_exceeded' => [401, ['detail' => ['status' => 'quota_exceeded', 'message' => 'Quota']], [], ElevenLabsInsufficientCredits::class, 'quota_exceeded', null, false],
    '401 auth' => [401, ['detail' => ['code' => 'invalid_api_key', 'message' => 'Invalid key']], [], ElevenLabsAuthFailed::class, 'invalid_api_key', null, false],
    '403' => [403, ['detail' => 'Forbidden'], [], ElevenLabsAuthFailed::class, null, null, false],
    '400 text too long' => [400, ['detail' => ['code' => 'text_too_long', 'message' => 'Too long']], [], ElevenLabsInvalidRequest::class, 'text_too_long', null, false],
    '404 voice' => [404, ['detail' => ['code' => 'voice_not_found', 'message' => 'Voice']], [], ElevenLabsInvalidRequest::class, 'voice_not_found', null, false],
    '422 validation list' => [422, ['detail' => [['loc' => ['body', 'text'], 'msg' => 'field required', 'type' => 'value_error.missing']]], [], ElevenLabsInvalidRequest::class, 'value_error.missing', null, false],
]);

it('never puts the API key or the text in the exception message', function (): void {
    $narration = str_repeat('Secret narration that must not leak. ', 20);
    Http::fake(['api.elevenlabs.io/*' => Http::response([
        'detail' => ['code' => 'invalid_voice_settings', 'message' => 'Bad key '.TEST_ELEVENLABS_KEY.' '.str_repeat('x', 1000)],
    ], 400)]);

    try {
        elevenLabs()->synthesize(sceneRequest($narration));
        $this->fail('Expected ElevenLabsInvalidRequest');
    } catch (ElevenLabsInvalidRequest $exception) {
        expect($exception->getMessage())->not->toContain(TEST_ELEVENLABS_KEY)
            ->and($exception->getMessage())->toContain('[redacted]')
            ->and($exception->getMessage())->not->toContain('Secret narration')
            ->and(mb_strlen($exception->getMessage()))->toBeLessThan(400);
    }
});

it('maps connection failures to a retryable server error', function (): void {
    Http::fake(['api.elevenlabs.io/*' => Http::failedConnection()]);

    expect(fn () => elevenLabs()->subscription())
        ->toThrow(fn (ElevenLabsServerError $e) => expect([$e->status, $e->errorCode, $e->isRetryable()])->toBe([null, 'connection_failed', true]));
});

it('refuses to call without an API key', function (?string $key): void {
    config()->set('services.elevenlabs.key', $key);
    Http::fake();

    expect(elevenLabs()->hasApiKey())->toBeFalse()
        ->and(fn () => elevenLabs()->synthesize(sceneRequest()))
        ->toThrow(fn (ElevenLabsAuthFailed $e) => expect([$e->status, $e->errorCode])->toBe([null, 'missing_api_key']));

    Http::assertNothingSent();
})->with(['null' => [null], 'empty' => [''], 'blank' => ['  ']]);

it('reads the subscription', function (): void {
    Http::fake(['api.elevenlabs.io/v1/user/subscription' => Http::response([
        'tier' => 'pro',
        'status' => 'active',
        'character_count' => 123_456,
        'character_limit' => 600_000,
        'next_character_count_reset_unix' => 1_767_225_600,
        'can_extend_character_limit' => true,
        'max_credit_limit_extension' => 'unlimited',
    ])]);

    $subscription = elevenLabs()->subscription();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://api.elevenlabs.io/v1/user/subscription'
        && $request->hasHeader('xi-api-key', TEST_ELEVENLABS_KEY));

    expect($subscription->characterCount)->toBe(123_456)
        ->and($subscription->characterLimit)->toBe(600_000)
        ->and($subscription->remaining())->toBe(476_544)
        ->and($subscription->resetsAt?->toIso8601String())->toBe('2026-01-01T00:00:00+00:00')
        ->and($subscription->tier)->toBe('pro')
        ->and($subscription->status)->toBe('active')
        ->and($subscription->canExtendCharacterLimit)->toBeTrue()
        ->and($subscription->maxCreditLimitExtension)->toBe('unlimited');
});

it('refuses a subscription without counts', function (): void {
    Http::fake(['api.elevenlabs.io/*' => Http::response(['tier' => 'pro'])]);

    expect(fn () => elevenLabs()->subscription())->toThrow(ElevenLabsServerError::class, 'invalid_response');
});

it('lists the models', function (): void {
    Http::fake(['api.elevenlabs.io/v1/models' => Http::response([
        [
            'model_id' => 'eleven_v3',
            'name' => 'Eleven v3',
            'can_do_text_to_speech' => true,
            'maximum_text_length_per_request' => 5000,
            'languages' => [['language_id' => 'en', 'name' => 'English'], ['language_id' => 'pt', 'name' => 'Portuguese']],
        ],
        ['model_id' => 'eleven_english_sts_v2', 'can_do_text_to_speech' => false, 'languages' => ['en']],
        ['name' => 'entry without id'],
    ])]);

    $models = elevenLabs()->models();

    expect($models)->toHaveCount(2)
        ->and($models[0]->modelId)->toBe('eleven_v3')
        ->and($models[0]->name)->toBe('Eleven v3')
        ->and($models[0]->canDoTextToSpeech)->toBeTrue()
        ->and($models[0]->maximumTextLengthPerRequest)->toBe(5000)
        ->and($models[0]->languages)->toBe(['en', 'pt'])
        ->and($models[1]->canDoTextToSpeech)->toBeFalse()
        ->and($models[1]->maximumTextLengthPerRequest)->toBeNull()
        ->and($models[1]->languages)->toBe(['en']);
});

/**
 * Runs `$call` with stack traces that keep every argument in full (PHP otherwise hides them or cuts strings at
 * 15 bytes, which would make a leak test pass for the wrong reason) and returns the exception it throws.
 */
function exceptionWithFullTrace(Closure $call): ElevenLabsException
{
    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
    $maxLength = ini_set('zend.exception_string_param_max_len', '1000000');

    try {
        $call();
    } catch (ElevenLabsException $exception) {
        return $exception;
    } finally {
        ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        ini_set('zend.exception_string_param_max_len', (string) $maxLength);
    }

    throw new RuntimeException('Expected an ElevenLabsException');
}

it('never leaks the API key through the exception, its string form or its trace', function (Closure $response, string $class): void {
    Http::fake(['api.elevenlabs.io/*' => $response]);

    $exception = exceptionWithFullTrace(fn () => elevenLabs()->synthesize(sceneRequest()));

    // Frames of our own code: every argument is a scalar, the request, or hidden by #[\SensitiveParameter]
    // (a closure there would be bound to the client, which holds the key).
    $ownFrames = array_filter(
        $exception->getTrace(),
        static fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'App\\Domain\\Audio\\'),
    );
    $arguments = array_merge(...array_map(static fn (array $frame): array => $frame['args'] ?? [], array_values($ownFrames)));

    expect($exception)->toBeInstanceOf($class)
        ->and($ownFrames)->not->toBeEmpty()
        ->and($arguments)->not->toBeEmpty()
        ->and((string) $exception)->not->toContain(TEST_ELEVENLABS_KEY)
        ->and($exception->getTraceAsString())->not->toContain(TEST_ELEVENLABS_KEY)
        ->and($exception->getMessage())->not->toContain(TEST_ELEVENLABS_KEY)
        ->and($exception->getPrevious())->toBeNull();

    foreach ($arguments as $argument) {
        expect($argument === null || is_scalar($argument) || $argument instanceof SensitiveParameterValue || $argument instanceof TtsRequest)
            ->toBeTrue('Unexpected argument in the trace: '.get_debug_type($argument));

        if (is_string($argument)) {
            expect($argument)->not->toContain(TEST_ELEVENLABS_KEY);
        }
    }
})->with([
    '401 echoing the key' => [
        fn () => Http::response(['detail' => ['code' => 'invalid_api_key', 'message' => 'Key '.TEST_ELEVENLABS_KEY.' is invalid', 'request_id' => TEST_ELEVENLABS_KEY]], 401),
        ElevenLabsAuthFailed::class,
    ],
    '429 echoing the key in the code' => [
        fn () => Http::response(['detail' => ['code' => 'limit_'.TEST_ELEVENLABS_KEY, 'message' => 'Too many for '.TEST_ELEVENLABS_KEY]], 429),
        ElevenLabsRateLimited::class,
    ],
    'connection error' => [fn () => Http::failedConnection(), ElevenLabsServerError::class],
]);

it('redacts the key in the code and request id taken from the API', function (): void {
    Http::fake(['api.elevenlabs.io/*' => Http::response(['detail' => ['code' => 'bad_'.TEST_ELEVENLABS_KEY, 'request_id' => 'r_'.TEST_ELEVENLABS_KEY]], 400)]);

    $exception = exceptionWithFullTrace(fn () => elevenLabs()->synthesize(sceneRequest()));

    expect($exception->errorCode)->toBe('bad_[redacted]')
        ->and($exception->requestId)->toBe('r_[redacted]');
});

it('refuses empty audio, invalid base64 and an odd PCM byte count', function (mixed $audio): void {
    Http::fake(['api.elevenlabs.io/*' => Http::response(['audio_base64' => $audio])]);

    expect(fn () => elevenLabs()->synthesize(sceneRequest()))
        ->toThrow(fn (ElevenLabsServerError $e) => expect([$e->status, $e->errorCode, $e->isRetryable()])->toBe([null, 'invalid_response', true]));
})->with([
    'empty string' => [''],
    'missing' => [null],
    'not a string' => [123],
    'invalid base64' => ['***not base64***'],
    'odd byte count' => [base64_encode("\x01\x02\x03")],
]);

it('refuses a successful response that is not JSON', function (): void {
    Http::fake(['api.elevenlabs.io/*' => Http::response('<html>ok</html>', 200)]);

    expect(fn () => elevenLabs()->synthesize(sceneRequest()))->toThrow(ElevenLabsServerError::class, 'invalid_response');
});

it('bills credits by the model rate', function (): void {
    $voice = Voice::factory()->make(['provider_voice_id' => 'v', 'model_id' => 'eleven_flash_v2_5', 'language' => 'en-US', 'settings' => []]);
    Http::fake(['api.elevenlabs.io/*' => Http::response(['audio_base64' => base64_encode("\0\0")])]);

    $result = elevenLabs()->synthesize(TtsRequest::forScene($voice, 's001', 'Hello.', 'calm', null, null));

    expect($result->billedCharacters)->toBe(6)
        ->and($result->billedCredits)->toBe(3);
});

it('treats 408 and 425 as retryable', function (int $status): void {
    Http::fake(['api.elevenlabs.io/*' => Http::response(['detail' => 'Try again'], $status)]);

    expect(fn () => elevenLabs()->synthesize(sceneRequest()))
        ->toThrow(fn (ElevenLabsServerError $e) => expect([$e->status, $e->isRetryable()])->toBe([$status, true]));
})->with(['408' => [408], '425' => [425]]);

it('reads unusual error bodies', function (int $status, mixed $body, array $headers, string $class, ?string $code, ?string $requestId, string $message): void {
    Http::fake(['api.elevenlabs.io/*' => Http::response($body, $status, $headers)]);

    $exception = exceptionWithFullTrace(fn () => elevenLabs()->synthesize(sceneRequest()));

    expect($exception)->toBeInstanceOf($class)
        ->and($exception->errorCode)->toBe($code)
        ->and($exception->requestId)->toBe($requestId)
        ->and($exception->getMessage())->toBe($message);
})->with([
    'HTML body' => [502, '<html>Bad gateway</html>', [], ElevenLabsServerError::class, null, null, 'ElevenLabs HTTP 502'],
    'no detail key' => [400, ['error' => 'nope'], [], ElevenLabsInvalidRequest::class, null, null, 'ElevenLabs HTTP 400'],
    'detail list of strings' => [422, ['detail' => ['bad', 'worse']], [], ElevenLabsInvalidRequest::class, null, null, 'ElevenLabs HTTP 422'],
    'empty detail list' => [422, ['detail' => []], [], ElevenLabsInvalidRequest::class, null, null, 'ElevenLabs HTTP 422'],
    'code from type' => [400, ['detail' => ['type' => 'validation_error', 'message' => 'Bad']], [], ElevenLabsInvalidRequest::class, 'validation_error', null, 'ElevenLabs HTTP 400 (validation_error): Bad'],
    'empty strings ignored' => [400, ['detail' => ['code' => '', 'message' => '']], [], ElevenLabsInvalidRequest::class, null, null, 'ElevenLabs HTTP 400'],
    'body request id wins over header' => [500, ['detail' => ['request_id' => 'body_id']], ['request-id' => 'header_id'], ElevenLabsServerError::class, null, 'body_id', 'ElevenLabs HTTP 500'],
    'insufficient_credits code on 400' => [400, ['detail' => ['code' => 'insufficient_credits']], [], ElevenLabsInsufficientCredits::class, 'insufficient_credits', null, 'ElevenLabs HTTP 400 (insufficient_credits)'],
    'other 4xx' => [409, ['detail' => 'Conflict'], [], ElevenLabsInvalidRequest::class, null, null, 'ElevenLabs HTTP 409: Conflict'],
]);

it('cuts long API messages to 300 characters', function (): void {
    Http::fake(['api.elevenlabs.io/*' => Http::response(['detail' => ['message' => str_repeat('é', 1000)]], 400)]);

    $exception = exceptionWithFullTrace(fn () => elevenLabs()->synthesize(sceneRequest()));

    expect($exception->getMessage())->toBe('ElevenLabs HTTP 400: '.str_repeat('é', 299).'…');
});

it('asks for another PCM rate and measures the duration at that rate (decision 66)', function (int $rate): void {
    // One second of audio at the requested rate.
    $pcm = str_repeat(pack('v', 321), $rate);
    Http::fake(['api.elevenlabs.io/*' => Http::response(['audio_base64' => base64_encode($pcm)])]);

    $result = elevenLabs()->synthesize(sceneRequest(), $rate);

    Http::assertSent(fn (Request $request): bool => $request->url() === "https://api.elevenlabs.io/v1/text-to-speech/voice_abc/with-timestamps?output_format=pcm_{$rate}");

    $wav = Wav::fromPcm16Mono($result->pcm, $result->sampleRate);

    expect($result->sampleRate)->toBe($rate)
        ->and($result->durationMs)->toBe(1000)
        ->and(unpack('V', substr($wav, 24, 4))[1])->toBe($rate)
        ->and(Wav::durationMs($wav))->toBe(1000);
})->with(['16 kHz' => [16_000], '22.05 kHz' => [22_050], '24 kHz' => [24_000], '44.1 kHz' => [44_100]]);

it('refuses an unsupported PCM rate before sending anything', function (int $rate): void {
    Http::fake();

    expect(fn () => elevenLabs()->synthesize(sceneRequest(), $rate))
        ->toThrow(InvalidArgumentException::class, "Unsupported PCM sample rate {$rate}");

    Http::assertNothingSent();
})->with(['48 kHz' => [48_000], '8 kHz' => [8_000], 'zero' => [0], 'negative' => [-24_000]]);

it('keeps 44.1 kHz as the default of the result and of the duration helper', function (): void {
    $pcm = str_repeat("\0\0", 22_050);

    $result = new TtsResult($pcm, null, null, null, 1, 1, TtsResult::pcmDurationMs($pcm));

    expect($result->sampleRate)->toBe(TtsResult::SAMPLE_RATE)
        ->and($result->durationMs)->toBe(500)
        ->and(TtsResult::pcmDurationMs($pcm, 24_000))->toBe(919)
        ->and(ElevenLabsClient::outputFormat(TtsResult::SAMPLE_RATE))->toBe(ElevenLabsClient::OUTPUT_FORMAT);
});
