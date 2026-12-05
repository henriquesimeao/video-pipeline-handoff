<?php

declare(strict_types=1);

use App\Console\Commands\VoiceSpikeCommand;
use App\Domain\Audio\Wav;
use App\Models\ProviderPrice;
use App\Models\Voice;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

const SPIKE_DIR = 'spikes/voice/20261205-163000';

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config()->set('services.elevenlabs.key', 'sk_test_key');

    // 19:30 UTC = 16:30 in São Paulo: the folder name uses the display timezone.
    $this->travelTo(CarbonImmutable::parse('2026-12-05 19:30:00', 'UTC'));

    $this->voice = Voice::factory()->create([
        'name' => 'Narrador',
        'provider_voice_id' => 'voice_real',
        'model_id' => 'eleven_multilingual_v2',
        'language' => 'en-US',
        'settings' => ['stability' => 0.5, 'similarity_boost' => 0.75],
    ]);

    ProviderPrice::factory()->create([
        'provider' => 'elevenlabs',
        'sku' => 'tts-pro-credit',
        'unit_type' => '1k chars',
        'unit_price_usd' => '0.165000',
        'valid_from' => '2026-12-01',
    ]);
});

/**
 * Narrations of the contract example, by scene id.
 *
 * @return array<string, string>
 */
function spikeNarrations(): array
{
    $script = json_decode((string) file_get_contents(base_path('docs/contracts/examples/elevator.v1.json')), true);

    return array_column($script['scenes'], 'narration', 'scene_id');
}

/**
 * TTS response of 0.5 s of PCM with an alignment that matches the text sent; request ids `req-<model>-<n>`.
 *
 * @return Closure(Request): mixed
 */
function spikeSuccess(): Closure
{
    $counts = [];

    return function (Request $request) use (&$counts): mixed {
        $model = (string) $request['model_id'];
        $counts[$model] = ($counts[$model] ?? 0) + 1;
        $characters = mb_str_split((string) $request['text']);
        $times = array_fill(0, count($characters), 0.01);

        return Http::response([
            'audio_base64' => base64_encode(str_repeat(pack('v', 500), 22_050)),
            'alignment' => [
                'characters' => $characters,
                'character_start_times_seconds' => $times,
                'character_end_times_seconds' => $times,
            ],
            'normalized_alignment' => null,
        ], 200, ['request-id' => "req-{$model}-{$counts[$model]}"]);
    };
}

/**
 * Fakes the ElevenLabs API: models list, subscription and TTS per model (missing model → stray request error).
 *
 * @param  array<string, Closure(Request): mixed>  $ttsByModel
 * @param  list<string>  $listedModels
 */
function fakeSpikeApi(array $ttsByModel, array $listedModels = ['eleven_v3', 'eleven_multilingual_v2']): void
{
    Http::fake(function (Request $request) use ($ttsByModel, $listedModels): mixed {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            $path === '/v1/models' => Http::response(array_map(static fn (string $id): array => [
                'model_id' => $id,
                'can_do_text_to_speech' => true,
                'maximum_text_length_per_request' => 5000,
                'languages' => [['language_id' => 'en', 'name' => 'English']],
            ], $listedModels)),
            $path === '/v1/user/subscription' => Http::response([
                'tier' => 'pro',
                'character_count' => 1_000,
                'character_limit' => 600_000,
                'next_character_count_reset_unix' => 1_767_225_600,
            ]),
            str_starts_with($path, '/v1/text-to-speech/') && isset($ttsByModel[(string) $request['model_id']]) => $ttsByModel[(string) $request['model_id']]($request),
            default => null,
        };
    });
}

/**
 * @return list<Request>
 */
function ttsRequestsFor(string $model): array
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/v1/text-to-speech/') && $request['model_id'] === $model)
        ->map(fn (array $pair): Request => $pair[0])
        ->values()
        ->all();
}

function spikeTtsSent(): bool
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/v1/text-to-speech/'))->isNotEmpty();
}

it('generates every model, writes the WAVs, full.wav and the report', function (): void {
    fakeSpikeApi(['eleven_v3' => spikeSuccess(), 'eleven_multilingual_v2' => spikeSuccess()]);
    $narrations = spikeNarrations();

    $chars = mb_strlen('[curious, slightly playful] ') + 2 * (mb_strlen($narrations['s001']) + mb_strlen($narrations['s002']) + mb_strlen($narrations['s003']));
    $cost = bcdiv(bcmul((string) $chars, '0.165000', 6), '1000', 4);

    $this->artisan('pipeline:voice-spike', [
        'voice' => $this->voice->id,
        '--models' => 'eleven_v3,eleven_multilingual_v2',
        '--force' => true,
    ])
        ->expectsOutputToContain('Modelos da conta (GET /v1/models)')
        ->expectsOutputToContain('Assinatura: 1.000 créditos usados de 600.000 (restam 599.000); renova em 31/12/2025 21:00 (America/Sao_Paulo)')
        ->expectsOutputToContain('Total a gastar: '.number_format($chars, 0, ',', '.')." caracteres (créditos) ≈ US$ {$cost}")
        ->assertExitCode(0)
        ->run();

    $disk = Storage::disk('local');
    foreach (['eleven_v3', 'eleven_multilingual_v2'] as $model) {
        foreach (['s001', 's002', 's003'] as $sceneId) {
            expect(Wav::durationMs((string) $disk->get(SPIKE_DIR."/{$model}/{$sceneId}.wav")))->toBe(500);
        }

        // 3 × 500 ms + 700 ms (Intro → The safety brake) + 300 ms (same section).
        expect(Wav::durationMs((string) $disk->get(SPIKE_DIR."/{$model}/full.wav")))->toBe(2_500);
    }

    $report = (string) $disk->get(SPIKE_DIR.'/report.md');
    expect($report)
        ->toContain('# Teste de modelos da ElevenLabs — 05/12/2026 16:30:00 (America/Sao_Paulo)')
        ->toContain('Voz: Narrador (`voice_real`)')
        ->toContain('## eleven_v3')
        ->toContain('Config: máx. 5000 caracteres, audio tags sim, stitching não, language_code sim. GET /v1/models: máx. 5000 caracteres, TTS sim.')
        ->toContain('## eleven_multilingual_v2')
        ->toContain('| s001 | '.mb_strlen('[curious, slightly playful] '.$narrations['s001']).' | 0,50 |')
        ->toContain('`req-eleven_multilingual_v2-3`')
        ->toContain('| sim | não | sim ('.mb_strlen($narrations['s002']).') |')
        ->toContain('`full.wav` com 2,50 s')
        ->toContain('Erros: nenhum.')
        ->not->toContain('sk_test_key');
});

it('uses each model continuity strategy and the delivery tags only where supported', function (): void {
    fakeSpikeApi(['eleven_v3' => spikeSuccess(), 'eleven_multilingual_v2' => spikeSuccess()]);
    $narrations = spikeNarrations();

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_v3,eleven_multilingual_v2', '--force' => true])
        ->assertExitCode(0)
        ->run();

    $v3 = ttsRequestsFor('eleven_v3');
    $v2 = ttsRequestsFor('eleven_multilingual_v2');

    expect($v3)->toHaveCount(3)
        ->and($v3[0]['text'])->toBe('[curious, slightly playful] '.$narrations['s001'])
        ->and($v3[0]['language_code'])->toBe('en')
        ->and($v3[0]->data())->not->toHaveKey('previous_text')
        ->and($v3[0]['next_text'])->toBe($narrations['s002'])
        ->and($v3[1]['text'])->toBe($narrations['s002'])
        ->and($v3[2]->data())->not->toHaveKey('previous_request_ids')
        ->and($v3[2]['previous_text'])->toBe($narrations['s002'])
        ->and($v3[2]['next_text'])->toBe($narrations['s004'])
        ->and($v3[0]->url())->toBe('https://api.elevenlabs.io/v1/text-to-speech/voice_real/with-timestamps?output_format=pcm_44100');

    expect($v2)->toHaveCount(3)
        ->and($v2[0]['text'])->toBe($narrations['s001'])
        ->and($v2[0]->data())->not->toHaveKey('previous_request_ids')
        ->and($v2[0]->data())->not->toHaveKey('language_code')
        ->and($v2[1]['previous_request_ids'])->toBe(['req-eleven_multilingual_v2-1'])
        ->and($v2[2]['previous_request_ids'])->toBe(['req-eleven_multilingual_v2-1', 'req-eleven_multilingual_v2-2'])
        ->and($v2[2]['previous_text'])->toBe($narrations['s002']);
});

it('sends nothing to the TTS endpoint when the confirmation is declined', function (): void {
    fakeSpikeApi(['eleven_v3' => spikeSuccess(), 'eleven_multilingual_v2' => spikeSuccess()]);

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_v3,eleven_multilingual_v2'])
        ->expectsConfirmation(VoiceSpikeCommand::CONFIRMATION, 'no')
        ->expectsOutputToContain('Cancelado: nenhum áudio foi gerado.')
        ->assertExitCode(0)
        ->run();

    expect(spikeTtsSent())->toBeFalse()
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('generates after the confirmation is accepted', function (): void {
    fakeSpikeApi(['eleven_v3' => spikeSuccess()]);

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_v3', '--scenes' => '1'])
        ->expectsConfirmation(VoiceSpikeCommand::CONFIRMATION, 'yes')
        ->assertExitCode(0)
        ->run();

    expect(ttsRequestsFor('eleven_v3'))->toHaveCount(1);
    Storage::disk('local')->assertExists([SPIKE_DIR.'/eleven_v3/s001.wav', SPIKE_DIR.'/eleven_v3/full.wav', SPIKE_DIR.'/report.md']);
});

it('refuses to run without an API key and sends nothing', function (): void {
    config()->set('services.elevenlabs.key', null);
    fakeSpikeApi([]);

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--force' => true])
        ->expectsOutputToContain('ELEVENLABS_API_KEY não está configurada')
        ->assertExitCode(1)
        ->run();

    Http::assertNothingSent();
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('refuses an unknown voice and sends nothing', function (string $voiceId): void {
    fakeSpikeApi([]);

    $this->artisan('pipeline:voice-spike', ['voice' => $voiceId, '--force' => true])
        ->expectsOutputToContain('Voz não encontrada')
        ->assertExitCode(1)
        ->run();

    Http::assertNothingSent();
})->with([
    'random uuid' => [(string) Str::uuid7()],
    'not a uuid' => ['abc'],
]);

it('reports a 429 on one model and still runs the next one', function (): void {
    fakeSpikeApi([
        'eleven_v3' => fn (): mixed => Http::response(['detail' => ['code' => 'rate_limit_exceeded', 'message' => 'Too many requests']], 429),
        'eleven_multilingual_v2' => spikeSuccess(),
    ]);

    $this->artisan('pipeline:voice-spike', [
        'voice' => $this->voice->id,
        '--models' => 'eleven_v3,eleven_multilingual_v2',
        '--scenes' => '2',
        '--force' => true,
    ])
        ->expectsOutputToContain('eleven_v3: 0/2 cena(s)')
        ->assertExitCode(1)
        ->run();

    $disk = Storage::disk('local');

    expect(ttsRequestsFor('eleven_v3'))->toHaveCount(1)
        ->and(ttsRequestsFor('eleven_multilingual_v2'))->toHaveCount(2)
        ->and($disk->files(SPIKE_DIR.'/eleven_v3'))->toBe([]);

    $disk->assertExists([
        SPIKE_DIR.'/eleven_multilingual_v2/s001.wav',
        SPIKE_DIR.'/eleven_multilingual_v2/s002.wav',
        SPIKE_DIR.'/eleven_multilingual_v2/full.wav',
    ]);

    expect((string) $disk->get(SPIKE_DIR.'/report.md'))
        ->toContain('- cena s001: ElevenLabs HTTP 429 (rate_limit_exceeded): Too many requests (temporário)')
        ->toContain('## eleven_multilingual_v2');
});

it('flags a requested model missing from GET /v1/models', function (): void {
    fakeSpikeApi([
        'eleven_v4' => fn (): mixed => Http::response(['detail' => ['code' => 'model_not_found', 'message' => 'Model not found']], 400),
    ], ['eleven_v3']);

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_v4', '--scenes' => '1', '--force' => true])
        ->expectsOutputToContain('O modelo eleven_v4 não aparece em GET /v1/models')
        ->assertExitCode(1)
        ->run();

    expect((string) Storage::disk('local')->get(SPIKE_DIR.'/report.md'))
        ->toContain('GET /v1/models: modelo ausente.')
        ->toContain('- cena s001: ElevenLabs HTTP 400 (model_not_found): Model not found');
});

it('stops a model before calling when a scene exceeds its character limit', function (): void {
    config()->set('pipeline.elevenlabs.models.eleven_multilingual_v2.max_chars', 50);
    fakeSpikeApi(['eleven_v3' => spikeSuccess(), 'eleven_multilingual_v2' => spikeSuccess()]);

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_multilingual_v2,eleven_v3', '--scenes' => '1', '--force' => true])
        ->assertExitCode(1)
        ->run();

    expect(ttsRequestsFor('eleven_multilingual_v2'))->toBe([])
        ->and(ttsRequestsFor('eleven_v3'))->toHaveCount(1)
        ->and((string) Storage::disk('local')->get(SPIKE_DIR.'/report.md'))->toContain('- cena s001: ElevenLabs (text_too_long)');
});

it('stops when the account cannot be read', function (): void {
    Http::fake(['api.elevenlabs.io/*' => Http::response(['detail' => ['code' => 'invalid_api_key', 'message' => 'Invalid API key']], 401)]);

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--force' => true])
        ->expectsOutputToContain('Falha ao consultar a ElevenLabs: ElevenLabs HTTP 401 (invalid_api_key)')
        ->assertExitCode(1)
        ->run();

    expect(spikeTtsSent())->toBeFalse();
});
