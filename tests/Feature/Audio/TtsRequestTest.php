<?php

declare(strict_types=1);

use App\Domain\Audio\ElevenLabs\ElevenLabsInvalidRequest;
use App\Domain\Audio\ElevenLabs\ModelCapabilities;
use App\Domain\Audio\ElevenLabs\TtsRequest;
use App\Models\Voice;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    Http::preventStrayRequests();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function ttsVoice(array $attributes = []): Voice
{
    return Voice::factory()->make([
        'provider_voice_id' => 'voice_abc',
        'model_id' => 'eleven_multilingual_v2',
        'language' => 'en-US',
        'settings' => ['stability' => 0.5, 'similarity_boost' => 0.75, 'style' => 0, 'use_speaker_boost' => true],
        'pronunciation_dict' => null,
        ...$attributes,
    ]);
}

it('builds an eleven_v3 request: audio tag, no stitching ids, language_code, neighbour texts', function (): void {
    $request = TtsRequest::forScene(
        ttsVoice(['model_id' => 'eleven_v3']), 's002', 'In the 1850s, a mechanic…', 'serious',
        'Every day you step…', 'The platform dropped…', ['req1', 'req2'],
    );

    expect($request->body())->toBe([
        'text' => '[serious] In the 1850s, a mechanic…',
        'model_id' => 'eleven_v3',
        'voice_settings' => ['stability' => 0.5, 'similarity_boost' => 0.75, 'style' => 0.0, 'use_speaker_boost' => true],
        'previous_text' => 'Every day you step…',
        'next_text' => 'The platform dropped…',
        'language_code' => 'en',
    ])->and($request->narration)->toBe('In the 1850s, a mechanic…')
        ->and($request->providerVoiceId)->toBe('voice_abc');
});

it('builds a stitching request with the last 3 request ids and no language_code for multilingual v2', function (): void {
    $request = TtsRequest::forScene(
        ttsVoice(), 's005', 'Narration.', 'serious', 'Before.', 'After.', ['r1', 'r2', '', 'r3', 'r4'],
    );

    expect($request->body())->toBe([
        'text' => 'Narration.',
        'model_id' => 'eleven_multilingual_v2',
        'voice_settings' => ['stability' => 0.5, 'similarity_boost' => 0.75, 'style' => 0.0, 'use_speaker_boost' => true],
        'previous_text' => 'Before.',
        'next_text' => 'After.',
        'previous_request_ids' => ['r2', 'r3', 'r4'],
    ]);
});

it('uses the model given to the factory instead of the voice model', function (): void {
    $request = TtsRequest::forScene(ttsVoice(), 's001', 'Hi.', 'warm', null, null, [], 'eleven_v3');

    expect($request->modelId)->toBe('eleven_v3')
        ->and($request->text)->toBe('[warm] Hi.');
});

it('omits empty neighbours, unknown or mistyped settings', function (): void {
    $voice = ttsVoice(['settings' => ['stability' => 1, 'speed' => 1.1, 'use_speaker_boost' => 'yes', 'style' => 'x', 'foo' => 3]]);

    expect(TtsRequest::forScene($voice, 's001', 'Hi.', null, '', '  ')->body())->toBe([
        'text' => 'Hi.',
        'model_id' => 'eleven_multilingual_v2',
        'voice_settings' => ['stability' => 1.0, 'speed' => 1.1],
    ]);
});

it('omits voice_settings when the voice has none', function (): void {
    expect(TtsRequest::forScene(ttsVoice(['settings' => []]), 's001', 'Hi.', null, null, null)->body())
        ->not->toHaveKey('voice_settings');
});

it('turns the pronunciation dictionary reference into one locator', function (?string $reference, array $expected): void {
    $body = TtsRequest::forScene(ttsVoice(['pronunciation_dict' => $reference]), 's001', 'Hi.', null, null, null)->body();

    expect($body['pronunciation_dictionary_locators'] ?? [])->toBe($expected);
})->with([
    'id only' => ['dict123', [['pronunciation_dictionary_id' => 'dict123']]],
    'id and version' => ['dict123:ver9', [['pronunciation_dictionary_id' => 'dict123', 'version_id' => 'ver9']]],
    'none' => [null, []],
    'blank' => ['  ', []],
]);

it('refuses a text longer than the model limit before calling, without the text in the message', function (): void {
    config()->set('pipeline.elevenlabs.models.eleven_v3.max_chars', 20);

    try {
        TtsRequest::forScene(ttsVoice(['model_id' => 'eleven_v3']), 's001', 'Exactly twenty chars', 'calm', null, null);
        $this->fail('Expected ElevenLabsInvalidRequest');
    } catch (ElevenLabsInvalidRequest $exception) {
        expect($exception->status)->toBeNull()
            ->and($exception->errorCode)->toBe('text_too_long')
            ->and($exception->isRetryable())->toBeFalse()
            ->and($exception->getMessage())->toContain('27')->toContain('20')
            ->and($exception->getMessage())->not->toContain('Exactly twenty');
    }

    expect(TtsRequest::forScene(ttsVoice(['model_id' => 'eleven_v3']), 's001', 'Exactly twenty chars', null, null, null)->text)
        ->toBe('Exactly twenty chars');
});

it('reads model capabilities from config and falls back to conservative defaults with a warning', function (): void {
    Log::spy();

    $known = ModelCapabilities::for('eleven_v4');
    $unknown = ModelCapabilities::for('eleven_future_v9');

    expect([$known->maxChars, $known->audioTags, $known->stitching, $known->languageCode, $known->known])
        ->toBe([100_000, false, true, true, true])
        ->and([$unknown->maxChars, $unknown->audioTags, $unknown->stitching, $unknown->languageCode, $unknown->known])
        ->toBe([5_000, false, false, false, false]);

    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context): bool => $context === ['model_id' => 'eleven_future_v9'],
    );
});

it('sends an unknown model without tags, stitching or language_code', function (): void {
    Log::spy();

    $body = TtsRequest::forScene(ttsVoice(['model_id' => 'eleven_future_v9']), 's001', 'Hi.', 'warm', 'Before.', null, ['r1'])->body();

    expect($body)->toBe([
        'text' => 'Hi.',
        'model_id' => 'eleven_future_v9',
        'voice_settings' => ['stability' => 0.5, 'similarity_boost' => 0.75, 'style' => 0.0, 'use_speaker_boost' => true],
        'previous_text' => 'Before.',
    ]);
});

it('hashes the scene inputs but not the neighbours (decision 56)', function (): void {
    $voice = ttsVoice();
    $base = TtsRequest::forScene($voice, 's001', 'Narration.', 'calm', 'Before.', 'After.', ['r1'])->inputHash();

    expect($base)->toMatch('/^[0-9a-f]{64}$/')
        ->and(TtsRequest::forScene($voice, 's001', 'Narration.', 'calm', 'Other before.', null, ['r9', 'r8'])->inputHash())->toBe($base)
        ->and(TtsRequest::forScene($voice, 's002', 'Narration.', 'calm', null, null)->inputHash())->not->toBe($base)
        ->and(TtsRequest::forScene($voice, 's001', 'Other narration.', 'calm', null, null)->inputHash())->not->toBe($base)
        ->and(TtsRequest::forScene($voice, 's001', 'Narration.', 'excited', null, null)->inputHash())->not->toBe($base)
        ->and(TtsRequest::forScene($voice, 's001', 'Narration.', null, null, null)->inputHash())->not->toBe($base)
        ->and(TtsRequest::forScene(ttsVoice(['provider_voice_id' => 'voice_xyz']), 's001', 'Narration.', 'calm', null, null)->inputHash())->not->toBe($base)
        ->and(TtsRequest::forScene($voice, 's001', 'Narration.', 'calm', null, null, [], 'eleven_flash_v2_5')->inputHash())->not->toBe($base)
        ->and(TtsRequest::forScene(ttsVoice(['settings' => ['stability' => 0.6]]), 's001', 'Narration.', 'calm', null, null)->inputHash())->not->toBe($base);
});

it('hashes settings regardless of key order and integral floats', function (): void {
    $a = ttsVoice(['settings' => ['stability' => 1, 'style' => 0, 'use_speaker_boost' => true]]);
    $b = ttsVoice(['settings' => ['use_speaker_boost' => true, 'style' => 0.0, 'stability' => 1.0, 'unknown' => 'ignored']]);

    expect(TtsRequest::forScene($a, 's001', 'Hi.', null, null, null)->inputHash())
        ->toBe(TtsRequest::forScene($b, 's001', 'Hi.', null, null, null)->inputHash());
});
