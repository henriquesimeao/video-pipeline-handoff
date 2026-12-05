<?php

declare(strict_types=1);

use App\Console\Commands\VoiceSpikeCommand;
use App\Domain\Audio\ElevenLabs\TtsRequest;
use App\Domain\Audio\Wav;
use App\Domain\Costs\CostMath;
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
        'sku' => 'tts-credit',
        'unit_type' => '1k credits',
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
 * Subscription body with `character_count` = `$used` (and the given reset).
 *
 * @return array<string, mixed>
 */
function spikeSubscription(int $used = 1_000, int $resetUnix = 1_767_225_600, int $limit = 600_000, string $tier = 'pro'): array
{
    return [
        'tier' => $tier,
        'character_count' => $used,
        'character_limit' => $limit,
        'next_character_count_reset_unix' => $resetUnix,
    ];
}

/**
 * Fakes the ElevenLabs API: models list, subscription and TTS per model (missing model → stray request error).
 *
 * @param  array<string, Closure(Request): mixed>  $ttsByModel
 * @param  list<string>  $listedModels
 * @param  (Closure(): mixed)|null  $subscription  answers each GET /v1/user/subscription (default: 1 000 used)
 */
function fakeSpikeApi(array $ttsByModel, array $listedModels = ['eleven_v3', 'eleven_multilingual_v2'], ?Closure $subscription = null): void
{
    $subscription ??= fn (): mixed => Http::response(spikeSubscription());

    Http::fake(function (Request $request) use ($ttsByModel, $listedModels, $subscription): mixed {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            $path === '/v1/models' => Http::response(array_map(static fn (string $id): array => [
                'model_id' => $id,
                'can_do_text_to_speech' => true,
                'maximum_text_length_per_request' => 5000,
                'languages' => [['language_id' => 'en', 'name' => 'English']],
            ], $listedModels)),
            $path === '/v1/user/subscription' => $subscription(),
            str_starts_with($path, '/v1/text-to-speech/') && isset($ttsByModel[(string) $request['model_id']]) => $ttsByModel[(string) $request['model_id']]($request),
            default => null,
        };
    });
}

/**
 * Answers the subscription calls in order with these bodies (the last one repeats).
 *
 * @param  list<mixed>  $responses  bodies, or a status code (int) for an error response
 * @return Closure(): mixed
 */
function subscriptionSequence(array $responses): Closure
{
    $index = 0;

    return function () use (&$index, $responses): mixed {
        $response = $responses[min($index++, count($responses) - 1)];

        return is_int($response)
            ? Http::response(['detail' => ['code' => 'busy', 'message' => 'Try later']], $response)
            : Http::response($response);
    };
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
    $cost = CostMath::cost(CostMath::amount($chars), '0.165000', 1000);

    $this->artisan('pipeline:voice-spike', [
        'voice' => $this->voice->id,
        '--models' => 'eleven_v3,eleven_multilingual_v2',
        '--force' => true,
    ])
        ->expectsOutputToContain('Modelos da conta (GET /v1/models)')
        ->expectsOutputToContain('Assinatura: 1.000 créditos usados de 600.000 (restam 599.000); renova em 31/12/2025 21:00 (America/Sao_Paulo)')
        ->expectsOutputToContain('Total a gastar: '.number_format($chars, 0, ',', '.').' caracteres, '.number_format($chars, 0, ',', '.')." créditos ≈ US$ {$cost}")
        ->expectsOutputToContain('Para copiar os arquivos para o host: docker compose cp app:'.Storage::disk('local')->path(SPIKE_DIR).' ./spikes/')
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
        ->toContain('Config: máx. 5000 caracteres, audio tags sim, stitching não, language_code sim, 1 crédito(s) por caractere. GET /v1/models: máx. 5000 caracteres, TTS sim.')
        ->toContain('## eleven_multilingual_v2')
        ->toContain('| s001 | '.mb_strlen('[curious, slightly playful] '.$narrations['s001']).' | '.mb_strlen('[curious, slightly playful] '.$narrations['s001']).' | 0,50 |')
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

/**
 * Credits of the first `$count` example scenes with a model (tags and rate included).
 */
function spikePredictedCredits(Voice $voice, string $model, int $count): int
{
    $script = json_decode((string) file_get_contents(base_path('docs/contracts/examples/elevator.v1.json')), true);
    $credits = 0;

    foreach (array_slice($script['scenes'], 0, $count) as $scene) {
        $credits += TtsRequest::forScene($voice, $scene['scene_id'], $scene['narration'], $scene['delivery'] ?? null, null, null, [], $model)->credits;
    }

    return $credits;
}

it('compares the predicted credits with the real subscription change per model', function (): void {
    $v3 = spikePredictedCredits($this->voice, 'eleven_v3', 2);
    $v2 = spikePredictedCredits($this->voice, 'eleven_multilingual_v2', 2);

    fakeSpikeApi(
        ['eleven_v3' => spikeSuccess(), 'eleven_multilingual_v2' => spikeSuccess()],
        subscription: subscriptionSequence([
            spikeSubscription(1_000),
            spikeSubscription(1_000 + $v3),
            spikeSubscription(1_000 + $v3 + $v2 + 5),
        ]),
    );

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_v3,eleven_multilingual_v2', '--scenes' => '2', '--force' => true])
        ->expectsOutputToContain("Créditos: previstos {$v3}, consumo real {$v3} (de 1000 para ".(1_000 + $v3).') — confere.')
        ->assertExitCode(0)
        ->run();

    expect((string) Storage::disk('local')->get(SPIKE_DIR.'/report.md'))
        ->toContain("Créditos: previstos {$v3}, consumo real {$v3} (de 1000 para ".(1_000 + $v3).') — confere.')
        ->toContain("Créditos: previstos {$v2}, consumo real ".($v2 + 5).' (de '.(1_000 + $v3).' para '.(1_000 + $v3 + $v2 + 5).') — diferença de 5.')
        ->toContain('Renovação do ciclo (`next_character_count_reset_unix`) igual nas 3 leituras da assinatura: sim (31/12/2025 21:00 (America/Sao_Paulo))');
});

it('flags a cycle reset during the test', function (): void {
    fakeSpikeApi(
        ['eleven_v3' => spikeSuccess()],
        subscription: subscriptionSequence([spikeSubscription(590_000), spikeSubscription(200, 1_769_904_000)]),
    );

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_v3', '--scenes' => '1', '--force' => true])
        ->assertExitCode(0)
        ->run();

    expect((string) Storage::disk('local')->get(SPIKE_DIR.'/report.md'))
        ->toContain('consumo real não comparável: o ciclo renovou durante o teste (renovação de 31/12/2025 21:00 (America/Sao_Paulo) para 31/01/2026 21:00 (America/Sao_Paulo)).')
        ->toContain('igual nas 2 leituras da assinatura: não (31/12/2025 21:00 (America/Sao_Paulo); 31/01/2026 21:00 (America/Sao_Paulo))');
});

it('reports a subscription that cannot be read after a model and keeps going', function (): void {
    fakeSpikeApi(
        ['eleven_v3' => spikeSuccess(), 'eleven_multilingual_v2' => spikeSuccess()],
        subscription: subscriptionSequence([spikeSubscription(1_000), 503, spikeSubscription(2_000)]),
    );

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_v3,eleven_multilingual_v2', '--scenes' => '1', '--force' => true])
        ->assertExitCode(0)
        ->run();

    expect(ttsRequestsFor('eleven_multilingual_v2'))->toHaveCount(1)
        ->and((string) Storage::disk('local')->get(SPIKE_DIR.'/report.md'))
        ->toContain('consumo real indisponível (falha ao ler a assinatura depois do modelo: ElevenLabs HTTP 503 (busy): Try later).')
        ->toContain('consumo real indisponível (a assinatura antes do modelo não pôde ser lida).')
        ->toContain('igual nas 2 leituras da assinatura: sim');
});

it('predicts half the credits for flash v2.5', function (): void {
    fakeSpikeApi(['eleven_flash_v2_5' => spikeSuccess()], ['eleven_flash_v2_5']);
    $chars = mb_strlen(spikeNarrations()['s001']);

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_flash_v2_5', '--scenes' => '1', '--force' => true])
        ->expectsOutputToContain("Total a gastar: {$chars} caracteres, ".(int) ceil($chars / 2).' créditos')
        ->assertExitCode(0)
        ->run();

    expect((string) Storage::disk('local')->get(SPIKE_DIR.'/report.md'))->toContain('0,5 crédito(s) por caractere');
});

it('keeps the scenes generated before a model fails and runs the next model', function (): void {
    $calls = 0;
    $success = spikeSuccess();

    fakeSpikeApi([
        'eleven_v3' => function (Request $request) use (&$calls, $success): mixed {
            return ++$calls === 2 ? Http::response(['detail' => 'Internal error'], 500) : $success($request);
        },
        'eleven_multilingual_v2' => spikeSuccess(),
    ]);

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_v3,eleven_multilingual_v2', '--force' => true])
        ->expectsOutputToContain('eleven_v3: 1/3 cena(s)')
        ->assertExitCode(1)
        ->run();

    $disk = Storage::disk('local');

    expect(ttsRequestsFor('eleven_v3'))->toHaveCount(2)
        ->and($disk->exists(SPIKE_DIR.'/eleven_v3/s001.wav'))->toBeTrue()
        ->and($disk->exists(SPIKE_DIR.'/eleven_v3/s002.wav'))->toBeFalse()
        ->and(Wav::durationMs((string) $disk->get(SPIKE_DIR.'/eleven_v3/full.wav')))->toBe(500)
        ->and(ttsRequestsFor('eleven_multilingual_v2'))->toHaveCount(3)
        ->and((string) $disk->get(SPIKE_DIR.'/report.md'))
        ->toContain('- cena s002: ElevenLabs HTTP 500: Internal error (temporário)')
        ->toContain('`full.wav` com 0,50 s');
});

it('shows the estimate without a cost when there is no usable price', function (?string $unitType, string $expected): void {
    ProviderPrice::query()->each(fn (ProviderPrice $price) => $price->delete());
    if ($unitType !== null) {
        ProviderPrice::factory()->create([
            'provider' => 'elevenlabs', 'sku' => 'tts-credit', 'unit_type' => $unitType, 'unit_price_usd' => '1.000000', 'valid_from' => '2026-12-01',
        ]);
    }
    fakeSpikeApi([]);

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_v3'])
        ->expectsOutputToContain($expected)
        ->expectsConfirmation(VoiceSpikeCommand::CONFIRMATION, 'no')
        ->assertExitCode(0)
        ->run();

    expect(spikeTtsSent())->toBeFalse();
})->with([
    'no price' => [null, 'créditos — sem preço vigente elevenlabs/tts-credit em Preços.'],
    'unit not in credits' => ['1k chars', 'créditos — unidade de preço não é por créditos: «1k chars».'],
    'unit not in characters' => ['second', 'créditos — unidade de preço não é por créditos: «second».'],
]);

it('warns when the planned credits pass the credits left in the cycle', function (): void {
    fakeSpikeApi([], subscription: fn (): mixed => Http::response(spikeSubscription(599_990)));

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_v3', '--scenes' => '1'])
        ->expectsOutputToContain('O total passa dos créditos restantes do ciclo: o excedente é cobrado à parte (decisão 60).')
        ->expectsConfirmation(VoiceSpikeCommand::CONFIRMATION, 'no')
        ->assertExitCode(0)
        ->run();
});

it('does not warn when the planned credits fit in the cycle', function (): void {
    fakeSpikeApi([]);

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_v3', '--scenes' => '1'])
        ->doesntExpectOutputToContain('O total passa dos créditos restantes')
        ->expectsConfirmation(VoiceSpikeCommand::CONFIRMATION, 'no')
        ->assertExitCode(0)
        ->run();
});

it('refuses invalid options and sends nothing', function (array $options, string $message): void {
    fakeSpikeApi([]);

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--force' => true, ...$options])
        ->expectsOutputToContain($message)
        ->assertExitCode(1)
        ->run();

    Http::assertNothingSent();
})->with([
    'empty models' => [['--models' => ''], 'Informe ao menos um modelo em --models.'],
    'only commas' => [['--models' => ' , ,'], 'Informe ao menos um modelo em --models.'],
    'model with a space' => [['--models' => 'eleven v3'], 'Modelo inválido em --models: «eleven v3».'],
    'model with a slash' => [['--models' => 'eleven_v3,../x'], 'Modelo inválido em --models: «../x».'],
    'zero scenes' => [['--scenes' => '0'], '--scenes deve ser um número inteiro de 1 a 999.'],
    'scenes not a number' => [['--scenes' => 'abc'], '--scenes deve ser um número inteiro de 1 a 999.'],
    'too many scenes' => [['--scenes' => '1000'], '--scenes deve ser um número inteiro de 1 a 999.'],
    'missing script' => [['--script' => 'docs/contracts/examples/missing.json'], 'Roteiro sem cenas ou ilegível'],
    'sample rate not allowed' => [['--sample-rate' => '48000'], '--sample-rate deve ser um destes valores: 16000, 22050, 24000, 44100.'],
    'sample rate not a number' => [['--sample-rate' => '24k'], '--sample-rate deve ser um destes valores: 16000, 22050, 24000, 44100.'],
    'sample rate empty' => [['--sample-rate' => ''], '--sample-rate deve ser um destes valores: 16000, 22050, 24000, 44100.'],
]);

it('uses every scene when --scenes is above the scene count', function (): void {
    fakeSpikeApi(['eleven_multilingual_v2' => spikeSuccess()]);
    $total = count(spikeNarrations());

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_multilingual_v2', '--scenes' => '999', '--force' => true])
        ->expectsOutputToContain("O roteiro tem só {$total} cena(s); serão usadas todas.")
        ->expectsOutputToContain("Serão geradas {$total} cena(s) com 1 modelo(s).")
        ->assertExitCode(0)
        ->run();

    expect(ttsRequestsFor('eleven_multilingual_v2'))->toHaveCount($total);
});

it('generates at the sample rate given in --sample-rate (decision 66)', function (): void {
    fakeSpikeApi(['eleven_v3' => spikeSuccess()], subscription: fn (): mixed => Http::response(spikeSubscription(tier: 'free')));

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_v3', '--sample-rate' => '24000', '--force' => true])
        ->doesntExpectOutputToContain('44,1 kHz')
        ->assertExitCode(0)
        ->run();

    $requests = ttsRequestsFor('eleven_v3');
    expect($requests)->toHaveCount(3);
    foreach ($requests as $request) {
        expect($request->url())->toBe('https://api.elevenlabs.io/v1/text-to-speech/voice_real/with-timestamps?output_format=pcm_24000');
    }

    $disk = Storage::disk('local');
    $scene = (string) $disk->get(SPIKE_DIR.'/eleven_v3/s001.wav');
    $full = (string) $disk->get(SPIKE_DIR.'/eleven_v3/full.wav');

    // spikeSuccess() returns 22 050 samples: 918,75 ms at 24 kHz → 919 ms.
    expect(unpack('V', substr($scene, 24, 4))[1])->toBe(24_000)
        ->and(unpack('V', substr($full, 24, 4))[1])->toBe(24_000)
        ->and(Wav::durationMs($scene))->toBe(919)
        // 3 × 918,75 ms + 700 ms + 300 ms of silence.
        ->and(Wav::durationMs($full))->toBe(3_756);

    expect((string) $disk->get(SPIKE_DIR.'/report.md'))
        ->toContain('- Formato: `pcm_24000` (WAV 16 bits mono 24 kHz)')
        ->toContain('| s001 | ')
        ->toContain('| 0,92 |')
        ->toContain('plano free')
        ->toContain('- Plano free: não permite uso comercial; a produção exige um plano pago (Pro ou superior, decisão 66).');
});

it('warns before the confirmation that 44.1 kHz needs Pro on a lower plan', function (?string $tier, string $planName): void {
    $body = spikeSubscription();
    $body['tier'] = $tier;
    fakeSpikeApi([], subscription: fn (): mixed => Http::response($body));

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_v3', '--scenes' => '1'])
        ->expectsOutputToContain("O plano {$planName} não gera PCM 44,1 kHz (exige Pro ou superior): a geração deve falhar. Para comparar os modelos, use --sample-rate=24000.")
        ->expectsConfirmation(VoiceSpikeCommand::CONFIRMATION, 'no')
        ->assertExitCode(0)
        ->run();

    expect(spikeTtsSent())->toBeFalse();
})->with([
    'free' => ['free', '«free»'],
    'starter' => ['starter', '«starter»'],
    'creator' => ['creator', '«creator»'],
    'unknown' => [null, 'da conta (desconhecido)'],
]);

it('does not warn about the plan on Pro or above, or below 44.1 kHz', function (string $tier, string $rate): void {
    fakeSpikeApi([], subscription: fn (): mixed => Http::response(spikeSubscription(tier: $tier)));

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_v3', '--scenes' => '1', '--sample-rate' => $rate])
        ->doesntExpectOutputToContain('não gera PCM 44,1 kHz')
        ->expectsConfirmation(VoiceSpikeCommand::CONFIRMATION, 'no')
        ->assertExitCode(0)
        ->run();
})->with([
    'pro at 44.1 kHz' => ['pro', '44100'],
    'scale at 44.1 kHz' => ['scale', '44100'],
    'free at 24 kHz' => ['free', '24000'],
    'free at 16 kHz' => ['free', '16000'],
]);

it('reports 44.1 kHz by default and no free-plan line on Pro', function (): void {
    fakeSpikeApi(['eleven_v3' => spikeSuccess()]);

    $this->artisan('pipeline:voice-spike', ['voice' => $this->voice->id, '--models' => 'eleven_v3', '--scenes' => '1', '--force' => true])
        ->assertExitCode(0)
        ->run();

    expect((string) Storage::disk('local')->get(SPIKE_DIR.'/report.md'))
        ->toContain('- Formato: `pcm_44100` (WAV 16 bits mono 44,1 kHz)')
        ->not->toContain('Plano free');
});
