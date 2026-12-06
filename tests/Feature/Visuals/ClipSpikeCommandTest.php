<?php

declare(strict_types=1);

use App\Console\Commands\ClipSpikeCommand;
use App\Domain\Characters\CharacterImages;
use App\Enums\CharacterImageRole;
use App\Models\Character;
use App\Models\CostLedger;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Support\CharacterFixtures;
use Tests\Support\OmniFakes;

const CLIP_SPIKE_KEY = 'AIza-test-clip-spike';

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake(syncWithCarbon: true);
    Storage::fake('local');
    config()->set('services.gemini.key', CLIP_SPIKE_KEY);
    $this->travelTo(now()->setDate(2026, 12, 6)->setTime(12, 30, 15)->utc());
});

function clipCharacter(): Character
{
    return CharacterFixtures::readyReferenceCharacter(['name' => 'Professor Teste']);
}

/**
 * @return array<string, mixed>
 */
function clipSpike(Character $character, array $options = []): array
{
    return ['prompt' => 'Medium close-up. He points at the counterweight.', '--character' => $character->getKey(), ...$options];
}

/**
 * The only run folder of the spike: `<Ymd-His>-<8 random characters>` (frozen time 2026-12-06 12:30:15 UTC = 09:30:15 São Paulo).
 */
function clipDirectory(): string
{
    $directories = Storage::disk('local')->directories('spikes/clips');

    expect($directories)->toHaveCount(1)
        ->and($directories[0])->toMatch('#^spikes/clips/20261206-093015-[0-9a-z]{8}$#');

    return $directories[0];
}

it('shows the plan and estimate, generates after confirmation and saves the clip, request and response', function (): void {
    OmniFakes::prices();
    $character = clipCharacter();
    $video = OmniFakes::mp4(6000);
    OmniFakes::fakeInteraction(Http::response(OmniFakes::inline($video, OmniFakes::usage())));

    $this->artisan('pipeline:clip-spike', clipSpike($character))
        ->expectsOutput('Modelo gemini-omni-1.2-flash, 8 s, 720p, 16:9, entrega inline (store false).')
        ->expectsOutput("Personagem: Professor Teste ({$character->getKey()}).")
        ->expectsOutputToContain('Referências, na ordem: sheet «folha 1» 32×18 image/png')
        ->expectsOutputToContain('; set «oficina 1» 32×18 image/png')
        ->expectsOutputToContain('Prompt: Medium close-up. He points at the counterweight.')
        ->expectsOutput('Custo estimado: US$ 0.5595 (vídeo 46336 tokens = US$ 0.5560; entrada 2340 tokens = US$ 0.0035).')
        ->expectsConfirmation(ClipSpikeCommand::CONFIRMATION, 'yes')
        ->expectsOutputToContain('Campos presentes na resposta: steps[user_input], steps[thought], steps[model_output], steps[model_output].content[video]')
        ->expectsOutput('Campos de usage: total_input_tokens, total_output_tokens, output_tokens_by_modality, total_thought_tokens, total_tokens, output_tokens_by_modality[video].')
        ->expectsOutput('Tokens: entrada 2600, vídeo 46336, texto + raciocínio 300 (raciocínio 300).')
        ->expectsOutput('Custo real (calculado, não registrado): US$ 0.5626 (vídeo 46336 tokens = US$ 0.5560; raciocínio + texto 300 tokens = US$ 0.0027; entrada 2600 tokens = US$ 0.0039).')
        ->expectsOutputToContain('Clipe: video/mp4, 5,9 KB, gerado em')
        ->expectsOutput('Interação: v1_interaction-1.')
        ->expectsOutputToContain('/clip.mp4')
        ->expectsOutputToContain('Para copiar para o host: docker compose cp app:')
        ->doesntExpectOutputToContain(CLIP_SPIKE_KEY)
        ->assertSuccessful();

    $disk = Storage::disk('local');
    $directory = clipDirectory();
    $sheet = $character->approvedImage(CharacterImageRole::Sheet);
    $set = $character->approvedImage(CharacterImageRole::Set);
    $sheetBytes = (string) $disk->get((string) $sheet?->path);
    $setBytes = (string) $disk->get((string) $set?->path);
    $request = json_decode((string) $disk->get("{$directory}/request.json"), true);
    $response = (string) $disk->get("{$directory}/response.json");

    expect($disk->get("{$directory}/clip.mp4"))->toBe($video)
        ->and($request['input'][0]['sha256'])->toBe($sheet?->sha256)
        ->and($request['input'][0]['label'])->toBe('sheet «folha 1»')
        ->and($request['input'][1]['sha256'])->toBe($set?->sha256)
        ->and($request['input'][2])->toBe(['type' => 'text', 'text' => "Medium close-up. He points at the counterweight.\n\nSame character, same workshop. No text, no logos."])
        ->and($request['store'])->toBeFalse()
        ->and((string) $disk->get("{$directory}/request.json"))->not->toContain(base64_encode($sheetBytes))
        ->and($response)->not->toContain(base64_encode($video))
        ->and($response)->toContain('base64 characters omitted')
        ->and($response.$disk->get("{$directory}/request.json"))->not->toContain(CLIP_SPIKE_KEY)
        ->and(CostLedger::query()->count())->toBe(0);

    Http::assertSent(fn (Request $request): bool => $request->url() === OmniFakes::INTERACTIONS
        && $request['input'][0]['data'] === base64_encode($sheetBytes)
        && $request['input'][1]['data'] === base64_encode($setBytes)
        && $request['response_format'] === ['type' => 'video', 'duration' => '8s', 'resolution' => '720p', 'aspect_ratio' => '16:9']
        && $request['store'] === false);
});

it('sends the roles of --refs in their order, with the given duration, resolution and aspect', function (): void {
    OmniFakes::prices();
    $character = clipCharacter();
    $portrait = app(CharacterImages::class)->add($character, CharacterImageRole::PortraitWide, CharacterFixtures::jpeg(32, 18, 9), 'retrato 16:9');
    app(CharacterImages::class)->approve($portrait);
    OmniFakes::fakeInteraction(Http::response(OmniFakes::inline()));

    $this->artisan('pipeline:clip-spike', clipSpike($character, [
        '--refs' => 'portrait_wide, sheet',
        '--duration' => '4',
        '--resolution' => '1080p',
        '--aspect' => '9:16',
        '--force' => true,
    ]))
        ->expectsOutput('Custo estimado: US$ 0.4205 (vídeo 34752 tokens = US$ 0.4170; entrada 2340 tokens = US$ 0.0035).')
        ->expectsOutput('Tokens: entrada 2340, vídeo 34752, texto + raciocínio 0 (raciocínio 0), estimado.')
        ->expectsOutput('Custo estimado (resposta sem usage; não registrado): US$ 0.4205 (vídeo 34752 tokens = US$ 0.4170; entrada 2340 tokens = US$ 0.0035).')
        ->assertSuccessful();

    $request = OmniFakes::interactionRequests()[0];
    expect($request['input'][0]['mime_type'])->toBe('image/jpeg')
        ->and($request['input'][1]['mime_type'])->toBe('image/png')
        ->and($request['response_format'])->toBe(['type' => 'video', 'duration' => '4s', 'resolution' => '1080p', 'aspect_ratio' => '9:16']);
});

it('finds the character by its exact name and appends no suffix when it has none', function (): void {
    $character = clipCharacter();
    $character->update(['prompt_suffix' => null]);
    OmniFakes::fakeInteraction(Http::response(OmniFakes::inline()));

    $this->artisan('pipeline:clip-spike', ['prompt' => 'He nods.', '--character' => 'Professor Teste', '--force' => true])
        ->expectsOutput('Custo estimado: indisponível — sem preço vigente google/gemini-omni-1.2-flash-output-video em Preços.')
        ->assertSuccessful();

    expect(OmniFakes::interactionRequests()[0]['input'][2]['text'])->toBe('He nods.');
});

it('with --delivery=uri polls the file and downloads the clip', function (): void {
    $character = clipCharacter();
    Http::fake(function (Request $request): mixed {
        return match (true) {
            $request->url() === OmniFakes::INTERACTIONS => Http::response(OmniFakes::uri('f1')),
            $request->url() === OmniFakes::BASE.'/v1beta/files/f1' => Http::response(['state' => 'ACTIVE']),
            $request->url() === OmniFakes::BASE.'/v1beta/files/f1:download?alt=media' => Http::response(OmniFakes::mp4()),
            default => throw new RuntimeException($request->url()),
        };
    });

    $this->artisan('pipeline:clip-spike', clipSpike($character, ['--delivery' => 'uri', '--force' => true]))
        ->expectsOutput('Modelo gemini-omni-1.2-flash, 8 s, 720p, 16:9, entrega uri (store true).')
        ->expectsOutputToContain('(1 leituras do arquivo)')
        ->assertSuccessful();

    Storage::disk('local')->assertExists(clipDirectory().'/clip.mp4');
});

it('sends nothing and writes nothing when the confirmation is declined', function (): void {
    $character = clipCharacter();
    Http::fake();
    $before = Storage::disk('local')->allFiles();

    $this->artisan('pipeline:clip-spike', clipSpike($character))
        ->expectsConfirmation(ClipSpikeCommand::CONFIRMATION, 'no')
        ->expectsOutput('Cancelado: nenhum clipe foi gerado.')
        ->assertSuccessful();

    Http::assertNothingSent();
    expect(Storage::disk('local')->allFiles())->toBe($before);
});

it('refuses before any request', function (Closure $arguments, string $error): void {
    $character = clipCharacter();
    Http::fake();

    $this->artisan('pipeline:clip-spike', [...clipSpike($character, ['--force' => true]), ...$arguments($character)])
        ->expectsOutput($error)
        ->assertFailed();

    Http::assertNothingSent();
    expect(Storage::disk('local')->directories('spikes'))->toBe([]);
})->with([
    'empty prompt' => [fn (): array => ['prompt' => '  '], 'Informe um prompt.'],
    'no character' => [fn (): array => ['--character' => ''], 'Informe --character=<id ou nome> de um personagem por referências.'],
    'unknown character' => [fn (): array => ['--character' => 'Ninguém'], 'Personagem não encontrado: «Ninguém».'],
    'unknown id' => [fn (): array => ['--character' => '019af3c2-7b1c-7d2e-8f3a-000000000000'], 'Personagem não encontrado: «019af3c2-7b1c-7d2e-8f3a-000000000000».'],
    'unknown role' => [fn (): array => ['--refs' => 'sheet,face'], '--refs: papel desconhecido «face»; use sheet, set, portrait_square, portrait_wide.'],
    'repeated role' => [fn (): array => ['--refs' => 'sheet,sheet'], '--refs: o papel «sheet» aparece duas vezes.'],
    'no approved image' => [fn (): array => ['--refs' => 'sheet,portrait_square'], 'O personagem «Professor Teste» não tem imagem aprovada para «portrait_square» (Retrato 1:1).'],
    'duration' => [fn (): array => ['--duration' => '20'], '--duration deve ser um número inteiro de segundos entre 3 e 15.'],
    'duration not a number' => [fn (): array => ['--duration' => '8.5'], '--duration deve ser um número inteiro de segundos entre 3 e 15.'],
    'resolution' => [fn (): array => ['--resolution' => '4k'], '--resolution deve ser um destes valores: 360p, 720p, 1080p.'],
    'aspect' => [fn (): array => ['--aspect' => '1:1'], '--aspect deve ser um destes valores: 16:9, 9:16.'],
    'delivery' => [fn (): array => ['--delivery' => 'gcs'], '--delivery deve ser um destes valores: inline, uri.'],
]);

it('refuses without a key', function (): void {
    config()->set('services.gemini.key', '');
    Http::fake();

    $this->artisan('pipeline:clip-spike', clipSpike(clipCharacter(), ['--force' => true]))
        ->expectsOutput('GEMINI_API_KEY não está configurada no .env; nada foi enviado à Gemini.')
        ->assertFailed();

    Http::assertNothingSent();
});

it('refuses a sprites character', function (): void {
    $character = Character::factory()->create(['name' => 'Sprite']);
    Http::fake();

    $this->artisan('pipeline:clip-spike', clipSpike($character, ['--force' => true]))
        ->expectsOutput('O personagem «Sprite» não é do tipo referências (decisão 100): o clipe usa as imagens aprovadas.')
        ->assertFailed();

    Http::assertNothingSent();
});

it('refuses an approved image missing or changed on disk', function (string $change, string $error): void {
    $character = clipCharacter();
    $sheet = $character->approvedImage(CharacterImageRole::Sheet);
    $change === 'missing'
        ? Storage::disk('local')->delete((string) $sheet?->path)
        : Storage::disk('local')->put((string) $sheet?->path, CharacterFixtures::png(seed: 99));
    Http::fake();

    $this->artisan('pipeline:clip-spike', clipSpike($character, ['--force' => true]))
        ->expectsOutput($error)
        ->assertFailed();

    Http::assertNothingSent();
})->with([
    'missing' => ['missing', 'A imagem aprovada «sheet» do personagem «Professor Teste» não está no disco.'],
    'changed' => ['changed', 'A imagem aprovada «sheet» do personagem «Professor Teste» mudou no disco (sha256 diferente).'],
]);

it('reports a refusal with its tokens, keeps the request and saves no clip', function (): void {
    OmniFakes::prices();
    OmniFakes::fakeInteraction(Http::response(OmniFakes::refusal('Blocked by safety filters.', ['total_input_tokens' => 2400, 'total_thought_tokens' => 200])));

    $this->artisan('pipeline:clip-spike', clipSpike(clipCharacter(), ['--force' => true]))
        ->expectsOutput('Falha ao gerar o clipe: Gemini (blocked): Blocked by safety filters.')
        ->expectsOutput('Tokens: entrada 2400, vídeo 0, texto + raciocínio 200 (raciocínio 200).')
        ->expectsOutput('Custo real (calculado, não registrado): US$ 0.0054 (raciocínio + texto 200 tokens = US$ 0.0018; entrada 2400 tokens = US$ 0.0036).')
        ->expectsOutputToContain('Pedido gravado em:')
        ->assertFailed();

    $disk = Storage::disk('local');
    $directory = clipDirectory();
    $disk->assertExists("{$directory}/request.json");
    $disk->assertExists("{$directory}/response.json");
    $disk->assertMissing("{$directory}/clip.mp4");
    expect(CostLedger::query()->count())->toBe(0);
});

it('reports an API error without the key', function (): void {
    OmniFakes::fakeInteraction(Http::response(['error' => ['message' => 'key '.CLIP_SPIKE_KEY.' invalid', 'status' => 'INVALID_ARGUMENT']], 400));

    $this->artisan('pipeline:clip-spike', clipSpike(clipCharacter(), ['--force' => true]))
        ->expectsOutputToContain('Falha ao gerar o clipe: Gemini HTTP 400 (INVALID_ARGUMENT): key [redacted] invalid')
        ->doesntExpectOutputToContain(CLIP_SPIKE_KEY)
        ->assertFailed();
});

it('names the file when the uri delivery times out', function (): void {
    config()->set('pipeline.character.omni_timeout_seconds', 10);
    Http::fake(function (Request $request): mixed {
        return $request->url() === OmniFakes::INTERACTIONS
            ? Http::response(OmniFakes::uri('slow1'))
            : Http::response(['state' => 'PROCESSING']);
    });

    $this->artisan('pipeline:clip-spike', clipSpike(clipCharacter(), ['--delivery' => 'uri', '--force' => true]))
        ->expectsOutputToContain('Falha ao gerar o clipe: Gemini (file_timeout): the file slow1 was not ACTIVE after 10 s')
        ->expectsOutput('O clipe foi gerado: o arquivo files/slow1 pode ficar disponível depois.')
        ->assertFailed();
});

it('prints the probable cost and writes response.json when an answer was paid but unusable', function (): void {
    OmniFakes::prices();
    $answer = OmniFakes::inline(usage: OmniFakes::usage());
    $answer['steps'][2]['content'][0]['data'] = '%%%';
    OmniFakes::fakeInteraction(Http::response($answer));

    $this->artisan('pipeline:clip-spike', clipSpike(clipCharacter(), ['--force' => true]))
        ->expectsOutputToContain('Falha ao gerar o clipe: Gemini (invalid_response): the video data is not valid base64.')
        ->expectsOutput('Tokens: entrada 2600, vídeo 46336, texto + raciocínio 300 (raciocínio 300).')
        ->expectsOutput('Custo provável (cobrado, sem clipe utilizável): US$ 0.5626 (vídeo 46336 tokens = US$ 0.5560; raciocínio + texto 300 tokens = US$ 0.0027; entrada 2600 tokens = US$ 0.0039).')
        ->expectsOutputToContain('Resposta (sem mídia) gravada em:')
        ->assertFailed();

    $directory = clipDirectory();
    $response = (string) Storage::disk('local')->get("{$directory}/response.json");
    Storage::disk('local')->assertMissing("{$directory}/clip.mp4");
    expect($response)->toContain('v1_interaction-1', 'total_input_tokens', '[3 base64 characters omitted]')
        ->and($response)->not->toContain('%%%')
        ->and(CostLedger::query()->count())->toBe(0);
});

it('estimates the probable cost when the unusable answer had no usage', function (): void {
    OmniFakes::prices();
    $answer = OmniFakes::inline();
    $answer['steps'][2]['content'][0]['data'] = '%%%';
    OmniFakes::fakeInteraction(Http::response($answer));

    $this->artisan('pipeline:clip-spike', clipSpike(clipCharacter(), ['--force' => true]))
        ->expectsOutput('Campos de usage: — (resposta sem usage).')
        ->expectsOutput('Tokens: entrada 2340, vídeo 46336, texto + raciocínio 0 (raciocínio 0), estimado.')
        ->expectsOutput('Custo provável (cobrado, sem clipe utilizável): US$ 0.5595 (vídeo 46336 tokens = US$ 0.5560; entrada 2340 tokens = US$ 0.0035).')
        ->assertFailed();

    Storage::disk('local')->assertExists(clipDirectory().'/response.json');
});

it('names the file and a curl line when the download fails after the retries', function (): void {
    OmniFakes::prices();
    Http::fake(function (Request $request): mixed {
        return match (true) {
            $request->url() === OmniFakes::INTERACTIONS => Http::response(OmniFakes::uri('abc123', null, OmniFakes::usage())),
            $request->url() === OmniFakes::BASE.'/v1beta/files/abc123' => Http::response(['state' => 'ACTIVE']),
            default => Http::response([], 503),
        };
    });

    $this->artisan('pipeline:clip-spike', clipSpike(clipCharacter(), ['--delivery' => 'uri', '--force' => true]))
        ->expectsOutputToContain('Falha ao gerar o clipe: Gemini HTTP 503')
        ->expectsOutput('Custo provável (cobrado, sem clipe utilizável): US$ 0.5626 (vídeo 46336 tokens = US$ 0.5560; raciocínio + texto 300 tokens = US$ 0.0027; entrada 2600 tokens = US$ 0.0039).')
        ->expectsOutput('O clipe foi gerado, mas não foi baixado: arquivo files/abc123.')
        ->expectsOutput('Para baixar depois: curl -H "x-goog-api-key: $GEMINI_API_KEY" -o clip.mp4 "https://generativelanguage.googleapis.com/v1beta/files/abc123:download?alt=media"')
        ->doesntExpectOutputToContain(CLIP_SPIKE_KEY)
        ->assertFailed();

    Storage::disk('local')->assertExists(clipDirectory().'/response.json');
    Http::assertSentCount(2 + 4);
});

it('prints the estimate as possibly billed when the request timed out', function (): void {
    OmniFakes::prices();
    Http::fake([OmniFakes::INTERACTIONS => Http::failedConnection('cURL error 28: Operation timed out')]);

    $this->artisan('pipeline:clip-spike', clipSpike(clipCharacter(), ['--force' => true]))
        ->expectsOutputToContain('Falha ao gerar o clipe: Gemini (request_timeout): no answer within 600 s')
        ->expectsOutput('Custo estimado (pode ter sido cobrado): US$ 0.5595 (vídeo 46336 tokens = US$ 0.5560; entrada 2340 tokens = US$ 0.0035).')
        ->assertFailed();

    Storage::disk('local')->assertMissing(clipDirectory().'/response.json');
});

it('explains a still-running interaction and prints the probable cost', function (): void {
    OmniFakes::prices();
    OmniFakes::fakeInteraction(Http::response(['id' => 'v1_running', 'status' => 'in_progress']));

    $this->artisan('pipeline:clip-spike', clipSpike(clipCharacter(), ['--force' => true]))
        ->expectsOutputToContain('a interação respondeu «in_progress» sem vídeo (id v1_running)')
        ->expectsOutputToContain('Custo provável (cobrado, sem clipe utilizável): US$ 0.5595')
        ->assertFailed();

    expect((string) Storage::disk('local')->get(clipDirectory().'/response.json'))->toContain('in_progress');
});

it('warns when the downloaded bytes are not an MP4', function (): void {
    OmniFakes::fakeInteraction(Http::response(OmniFakes::inline('this is certainly not an iso media file')));

    $this->artisan('pipeline:clip-spike', clipSpike(clipCharacter(), ['--force' => true]))
        ->expectsOutput('Os bytes não parecem um MP4 (sem a caixa ftyp): confira o arquivo.')
        ->assertSuccessful();
});

it('keeps two runs in the same second in separate folders', function (): void {
    $character = clipCharacter();
    OmniFakes::fakeInteraction(Http::response(OmniFakes::inline()));

    $this->artisan('pipeline:clip-spike', clipSpike($character, ['--force' => true]))->assertSuccessful();
    $this->artisan('pipeline:clip-spike', clipSpike($character, ['--force' => true]))->assertSuccessful();

    $directories = Storage::disk('local')->directories('spikes/clips');
    expect($directories)->toHaveCount(2)
        ->and($directories[0])->not->toBe($directories[1]);
    foreach ($directories as $directory) {
        Storage::disk('local')->assertExists("{$directory}/clip.mp4");
    }
});
