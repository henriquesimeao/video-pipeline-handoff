<?php

declare(strict_types=1);

use App\Domain\Audio\ElevenLabs\ElevenLabsInvalidRequest;
use App\Domain\Audio\ElevenLabs\ModelCapabilities;
use App\Domain\Audio\ElevenLabs\TtsRequest;
use App\Domain\Scripts\ScriptChecksum;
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

it('hashes the scene inputs but not the neighbours (decisions 56 and 63)', function (): void {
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
        ->and(TtsRequest::forScene(ttsVoice(['settings' => ['stability' => 0.6]]), 's001', 'Narration.', 'calm', null, null)->inputHash())->not->toBe($base)
        ->and(TtsRequest::forScene(ttsVoice(['pronunciation_dict' => 'dict1']), 's001', 'Narration.', 'calm', null, null)->inputHash())->not->toBe($base)
        ->and(TtsRequest::forScene(ttsVoice(['pronunciation_dict' => 'dict1:v2']), 's001', 'Narration.', 'calm', null, null)->inputHash())
        ->not->toBe(TtsRequest::forScene(ttsVoice(['pronunciation_dict' => 'dict1']), 's001', 'Narration.', 'calm', null, null)->inputHash());
});

it('hashes the text sent and the language_code', function (): void {
    $v3 = ttsVoice(['model_id' => 'eleven_v3']);
    $request = TtsRequest::forScene($v3, 's001', 'Narration.', 'calm', null, null);

    expect($request->inputHash())->toBe(ScriptChecksum::forPayload([
        'scene_id' => 's001',
        'text' => '[calm] Narration.',
        'delivery' => 'calm',
        'voice_id' => 'voice_abc',
        'model_id' => 'eleven_v3',
        'settings' => (object) ['stability' => 0.5, 'similarity_boost' => 0.75, 'style' => 0.0, 'use_speaker_boost' => true],
        'pronunciation_dictionary_locators' => [],
        'language_code' => 'en',
        'output_format' => 'pcm_44100',
    ]))
        // Same voice, other language: only language_code changes (v3 sends it).
        ->and(TtsRequest::forScene(ttsVoice(['model_id' => 'eleven_v3', 'language' => 'pt-BR']), 's001', 'Narration.', 'calm', null, null)->inputHash())
        ->not->toBe($request->inputHash())
        // multilingual v2 does not send language_code, so the voice language does not matter there.
        ->and(TtsRequest::forScene(ttsVoice(['language' => 'pt-BR']), 's001', 'Narration.', 'calm', null, null)->inputHash())
        ->toBe(TtsRequest::forScene(ttsVoice(), 's001', 'Narration.', 'calm', null, null)->inputHash());
});

it('exposes the tag prefix length so the plain narration can be cut back out', function (string $model, ?string $delivery, int $prefixLength): void {
    $request = TtsRequest::forScene(ttsVoice(['model_id' => $model]), 's001', 'Patented in [1854], ação.', $delivery, null, null);

    expect($request->tagPrefixLength)->toBe($prefixLength)
        ->and(mb_substr($request->text, $request->tagPrefixLength))->toBe('Patented in [1854], ação.')
        ->and($request->narration)->toBe('Patented in [1854], ação.');
})->with([
    'v3 with delivery' => ['eleven_v3', 'sério', 8],
    'v3 without delivery' => ['eleven_v3', null, 0],
    'v3 blank delivery' => ['eleven_v3', '  ', 0],
    'no-tag model' => ['eleven_multilingual_v2', 'sério', 0],
]);

it('predicts the credits of the text sent with the model rate (decision 64)', function (string $model, string $narration, ?string $delivery, int $characters, int $credits): void {
    $request = TtsRequest::forScene(ttsVoice(['model_id' => $model]), 's001', $narration, $delivery, null, null);

    expect($request->characterCount())->toBe($characters)
        ->and($request->credits)->toBe($credits);
})->with([
    'v3 counts the tag' => ['eleven_v3', 'Hello.', 'calm', 13, 13],
    'multilingual 1 per char' => ['eleven_multilingual_v2', 'Olá, ação!', 'calm', 10, 10],
    'flash rounds half up' => ['eleven_flash_v2_5', 'abc', null, 3, 2],
    'flash even' => ['eleven_flash_v2_5', 'abcd', null, 4, 2],
]);

it('computes credits with bcmath, never float rounding', function (): void {
    config()->set('pipeline.elevenlabs.models.eleven_v4.credits_per_char', 0.3);

    expect(ModelCapabilities::for('eleven_v4')->creditsFor(10))->toBe(3)
        ->and(ModelCapabilities::for('eleven_v4')->creditsFor(11))->toBe(4)
        ->and(ModelCapabilities::for('eleven_v4')->creditsFor(0))->toBe(0);
});

it('reads model ids with dots from the config map', function (): void {
    Log::spy();
    config()->set('pipeline.elevenlabs.models', [
        'eleven_v5.1' => ['max_chars' => 777, 'audio_tags' => true, 'stitching' => true, 'language_code' => false, 'credits_per_char' => 0.25],
    ]);

    $capabilities = ModelCapabilities::for('eleven_v5.1');

    expect([$capabilities->maxChars, $capabilities->audioTags, $capabilities->stitching, $capabilities->languageCode, $capabilities->creditsPerChar, $capabilities->known])
        ->toBe([777, true, true, false, 0.25, true]);
    Log::shouldNotHaveReceived('warning');
});

it('treats an entry with a missing or invalid credits_per_char as unknown', function (mixed $credits): void {
    Log::spy();
    config()->set('pipeline.elevenlabs.models.eleven_v4.credits_per_char', $credits);

    $capabilities = ModelCapabilities::for('eleven_v4');

    expect([$capabilities->known, $capabilities->creditsPerChar, $capabilities->maxChars])->toBe([false, 1.0, 5_000]);
    Log::shouldHaveReceived('warning')->once();
})->with(['null' => [null], 'zero' => [0], 'negative' => [-1.0], 'string' => ['0.5']]);

it('sends language_code only for a two-letter primary subtag', function (string $language, ?string $expected): void {
    $request = TtsRequest::forScene(ttsVoice(['model_id' => 'eleven_v3', 'language' => $language]), 's001', 'Hi.', null, null, null);

    expect($request->languageCode)->toBe($expected)
        ->and(array_key_exists('language_code', $request->body()))->toBe($expected !== null);
})->with([
    'en-US' => ['en-US', 'en'],
    'pt' => ['pt', 'pt'],
    'upper case' => ['EN-us', 'en'],
    'script and region' => ['zh-Hans-CN', 'zh'],
    'three letters' => ['fil-PH', null],
    'empty' => ['', null],
    'not letters' => ['e1-US', null],
]);

it('refuses a malformed pronunciation dictionary reference before calling', function (string $reference): void {
    try {
        TtsRequest::forScene(ttsVoice(['pronunciation_dict' => $reference]), 's001', 'Hi.', null, null, null);
        $this->fail('Expected ElevenLabsInvalidRequest');
    } catch (ElevenLabsInvalidRequest $exception) {
        expect($exception->status)->toBeNull()
            ->and($exception->errorCode)->toBe('invalid_pronunciation_dictionary')
            ->and($exception->isRetryable())->toBeFalse();
    }
})->with([
    'two colons' => ['dict:v1:extra'],
    'empty id' => [':v1'],
    'empty version' => ['dict:'],
    'only colon' => [':'],
    'blank version' => ['dict:  '],
]);

it('trims the parts of the pronunciation dictionary reference', function (): void {
    expect(TtsRequest::forScene(ttsVoice(['pronunciation_dict' => ' dict1 : v2 ']), 's001', 'Hi.', null, null, null)->pronunciationDictionaryLocators)
        ->toBe([['pronunciation_dictionary_id' => 'dict1', 'version_id' => 'v2']]);
});

it('casts numeric strings in settings and drops unusable values with a warning', function (): void {
    Log::spy();
    $voice = ttsVoice(['settings' => [
        'stability' => '0.5',
        'similarity_boost' => ' 0.75 ',
        'style' => 'high',
        'speed' => '1e400',
        'use_speaker_boost' => 'true',
        'unknown' => 'ignored',
    ]]);

    expect(TtsRequest::forScene($voice, 's001', 'Hi.', null, null, null)->voiceSettings)
        ->toBe(['stability' => 0.5, 'similarity_boost' => 0.75]);

    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context): bool => $context['settings'] === ['style', 'speed', 'use_speaker_boost']
            && $context['voice_id'] === $voice->getKey(),
    );
});

it('skips null settings without a warning', function (): void {
    Log::spy();

    expect(TtsRequest::forScene(ttsVoice(['settings' => ['stability' => null, 'use_speaker_boost' => null, 'style' => 0.1]]), 's001', 'Hi.', null, null, null)->voiceSettings)
        ->toBe(['style' => 0.1]);

    Log::shouldNotHaveReceived('warning');
});

it('hashes settings regardless of key order and integral floats', function (): void {
    $a = ttsVoice(['settings' => ['stability' => 1, 'style' => 0, 'use_speaker_boost' => true]]);
    $b = ttsVoice(['settings' => ['use_speaker_boost' => true, 'style' => 0.0, 'stability' => 1.0, 'unknown' => 'ignored']]);

    expect(TtsRequest::forScene($a, 's001', 'Hi.', null, null, null)->inputHash())
        ->toBe(TtsRequest::forScene($b, 's001', 'Hi.', null, null, null)->inputHash());
});
