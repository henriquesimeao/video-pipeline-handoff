<?php

declare(strict_types=1);

use App\Domain\Audio\ElevenLabs\ElevenLabsAuthFailed;
use App\Domain\Audio\ElevenLabs\ElevenLabsException;
use App\Domain\Audio\ElevenLabs\ElevenLabsInsufficientCredits;
use App\Domain\Audio\ElevenLabs\ElevenLabsInvalidRequest;
use App\Domain\Audio\ElevenLabs\ElevenLabsRateLimited;
use App\Domain\Audio\ElevenLabs\ElevenLabsServerError;
use App\Domain\Music\ElevenLabsMusicClient;
use App\Domain\Music\InvalidMusicResponse;
use App\Domain\Music\MusicSettings;
use Illuminate\Support\Facades\Http;
use Tests\Support\MusicFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('services.elevenlabs.key', 'sk_secret_music_key');
});

function musicClient(): ElevenLabsMusicClient
{
    return app(ElevenLabsMusicClient::class);
}

function composeError(): ElevenLabsException
{
    try {
        musicClient()->compose('calm piano', 150_000);
    } catch (ElevenLabsException $exception) {
        return $exception;
    }

    throw new RuntimeException('compose() did not throw.');
}

it('returns the audio bytes, mime type and request id', function (): void {
    $bytes = MusicFakes::mp3('mreq-9');
    Http::fake(['api.elevenlabs.io/v1/music*' => MusicFakes::success('mreq-9', $bytes)]);

    $music = musicClient()->compose('calm piano', 30_000);

    expect($music->bytes)->toBe($bytes)
        ->and($music->mime)->toBe('audio/mpeg')
        ->and($music->requestId)->toBe('mreq-9');
    Http::assertSent(fn ($request): bool => $request['music_length_ms'] === 30_000 && $request['model_id'] === 'music_v2_5');
});

it('falls back to the format mime type when the response says octet-stream', function (): void {
    Http::fake(['api.elevenlabs.io/v1/music*' => Http::response(MusicFakes::mp3(), 200, ['Content-Type' => 'application/octet-stream'])]);

    expect(musicClient()->compose('calm piano', 30_000)->mime)->toBe('audio/mpeg')
        ->and(musicClient()->compose('calm piano', 30_000)->requestId)->toBeNull();
});

it('accepts an MP3 starting with an ID3 tag or an MPEG frame sync', function (string $start): void {
    $bytes = $start.str_repeat("\x00", ElevenLabsMusicClient::MIN_AUDIO_BYTES);
    Http::fake(['api.elevenlabs.io/v1/music*' => MusicFakes::success('mreq-1', $bytes)]);

    expect(musicClient()->compose('calm piano', 30_000)->bytes)->toBe($bytes);
})->with([
    'ID3' => ['ID3'],
    'frame sync FF FB' => ["\xFF\xFB"],
    'frame sync FF E0' => ["\xFF\xE0"],
    'frame sync FF F3' => ["\xFF\xF3"],
]);

it('refuses a 200 answer that is not real audio, without retry', function (Closure $response, string $reason): void {
    Http::fake(['api.elevenlabs.io/v1/music*' => $response]);

    $exception = composeError();

    expect($exception)->toBeInstanceOf(InvalidMusicResponse::class)
        ->and($exception->errorCode)->toBe('invalid_response')
        ->and($exception->status)->toBe(200)
        ->and($exception->isRetryable())->toBeFalse()
        ->and($exception->getMessage())->toContain($reason);
})->with([
    'empty body' => [fn () => Http::response('', 200, ['Content-Type' => 'audio/mpeg']), 'has 0 bytes'],
    'JSON body' => [fn () => Http::response(['detail' => 'no audio'], 200), 'application/json'],
    'text body' => [fn () => Http::response(str_repeat('x', 20_000), 200, ['Content-Type' => 'text/html']), 'text/html'],
    'too small MP3' => [fn () => Http::response("ID3\x04".str_repeat("\x00", 9_000), 200, ['Content-Type' => 'audio/mpeg']), 'at least 10240'],
    'one byte short' => [fn () => Http::response('ID3'.str_repeat("\x00", ElevenLabsMusicClient::MIN_AUDIO_BYTES - 4), 200, ['Content-Type' => 'audio/mpeg']), 'at least 10240'],
    'no MP3 signature' => [fn () => Http::response('RIFF'.str_repeat("\x00", 20_000), 200, ['Content-Type' => 'audio/mpeg']), 'MP3 signature'],
    'FF without sync bits' => [fn () => Http::response("\xFF\xDF".str_repeat("\x00", 20_000), 200, ['Content-Type' => 'audio/mpeg']), 'MP3 signature'],
]);

it('keeps the request id of an invalid answer', function (): void {
    Http::fake(['api.elevenlabs.io/v1/music*' => Http::response('', 200, ['request-id' => 'mreq-bad'])]);

    expect(composeError()->requestId)->toBe('mreq-bad');
});

it('uses the music timeout, not the speech timeout', function (?int $configured, int $expected): void {
    config()->set('services.elevenlabs.timeout', 120);
    if ($configured !== null) {
        config()->set('pipeline.music.timeout', $configured);
    } else {
        config()->set('pipeline.music', array_diff_key(config('pipeline.music'), ['timeout' => true]));
    }
    $seen = null;
    Http::fake(['api.elevenlabs.io/v1/music*' => function ($request, array $options) use (&$seen): mixed {
        $seen = $options['timeout'] ?? null;

        return MusicFakes::success('mreq-1');
    }]);

    musicClient()->compose('calm piano', 30_000);

    expect($seen)->toBe($expected);
})->with([
    'configured' => [450, 450],
    'default' => [null, 300],
]);

it('maps error responses to the ElevenLabs exceptions', function (int $status, array $body, string $class, bool $retryable): void {
    Http::fake(['api.elevenlabs.io/v1/music*' => Http::response($body, $status)]);

    $exception = composeError();

    expect($exception)->toBeInstanceOf($class)
        ->and($exception->status)->toBe($status)
        ->and($exception->isRetryable())->toBe($retryable);
})->with([
    '422 list' => [422, ['detail' => [['msg' => 'bad prompt', 'type' => 'value_error']]], ElevenLabsInvalidRequest::class, false],
    '429' => [429, ['detail' => ['code' => 'rate_limit_exceeded', 'message' => 'slow down']], ElevenLabsRateLimited::class, true],
    '402' => [402, ['detail' => ['code' => 'payment_required', 'message' => 'paid plan']], ElevenLabsInsufficientCredits::class, false],
    '401' => [401, ['detail' => ['code' => 'invalid_api_key', 'message' => 'bad key']], ElevenLabsAuthFailed::class, false],
    '500' => [500, ['detail' => 'boom'], ElevenLabsServerError::class, true],
]);

it('refuses out-of-range lengths and an empty prompt before calling', function (string $prompt, int $length, string $code): void {
    Http::fake();

    try {
        musicClient()->compose($prompt, $length);
        $this->fail('compose() did not throw.');
    } catch (ElevenLabsInvalidRequest $exception) {
        expect($exception->errorCode)->toBe($code);
    }

    Http::assertNothingSent();
})->with([
    'too short' => ['calm', MusicSettings::MIN_LENGTH_MS - 1, 'invalid_music_length'],
    'too long' => ['calm', MusicSettings::MAX_LENGTH_MS + 1, 'invalid_music_length'],
    'empty prompt' => ['  ', 30_000, 'empty_prompt'],
]);

it('refuses to call without a key', function (): void {
    config()->set('services.elevenlabs.key', '');
    Http::fake();

    expect(musicClient()->hasApiKey())->toBeFalse()
        ->and(composeError())->toBeInstanceOf(ElevenLabsAuthFailed::class);
    Http::assertNothingSent();
});

it('never puts the key in the exception text or trace', function (Closure $response): void {
    Http::fake(['api.elevenlabs.io/v1/music*' => $response]);

    $exception = composeError();

    expect((string) $exception)->not->toContain('sk_secret_music_key')
        ->and($exception->getTraceAsString())->not->toContain('sk_secret_music_key');
})->with([
    '401 echoing the key' => [fn () => Http::response(['detail' => ['code' => 'invalid_api_key', 'message' => 'key sk_secret_music_key invalid']], 401)],
    '429' => [fn () => Http::response(['detail' => 'slow'], 429)],
    'connection error' => [fn () => Http::failedConnection()],
]);

it('computes credits per length, rounding up', function (int $lengthMs, int $credits): void {
    $settings = new MusicSettings('music_v2_5', 150_000, 900, 'mp3_48000_192');

    expect($settings->credits($lengthMs))->toBe($credits);
})->with([
    '2:30' => [150_000, 2_250],
    '1 min' => [60_000, 900],
    '3 s' => [3_000, 45],
    '1 ms over' => [60_001, 901],
]);

it('refuses invalid settings', function (array $config): void {
    config()->set('pipeline.music', $config);

    MusicSettings::fromConfig();
})->with([
    'length too short' => [['model_id' => 'music_v2_5', 'length_ms' => 1_000, 'credits_per_minute' => 900, 'output_format' => 'mp3_48000_192']],
    'credits zero' => [['model_id' => 'music_v2_5', 'length_ms' => 150_000, 'credits_per_minute' => 0, 'output_format' => 'mp3_48000_192']],
    'bad format' => [['model_id' => 'music_v2_5', 'length_ms' => 150_000, 'credits_per_minute' => 900, 'output_format' => 'mp3 & rm']],
    'no model' => [['length_ms' => 150_000, 'credits_per_minute' => 900, 'output_format' => 'mp3_48000_192']],
    'timeout zero' => [['model_id' => 'music_v2_5', 'length_ms' => 150_000, 'credits_per_minute' => 900, 'output_format' => 'mp3_48000_192', 'timeout' => 0]],
    'timeout as text' => [['model_id' => 'music_v2_5', 'length_ms' => 150_000, 'credits_per_minute' => 900, 'output_format' => 'mp3_48000_192', 'timeout' => '300']],
])->throws(InvalidArgumentException::class);
