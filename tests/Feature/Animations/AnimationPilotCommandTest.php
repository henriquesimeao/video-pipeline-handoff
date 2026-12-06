<?php

declare(strict_types=1);

use App\Console\Commands\AnimationPilotCommand;
use App\Domain\Animations\Claude\AnthropicClient;
use App\Domain\Animations\Claude\AnthropicFailure;
use App\Domain\Animations\Claude\AnthropicUsage;
use App\Domain\Animations\Pilot\AnimationPromptBuilder;
use App\Domain\Animations\Pilot\GeneratedPage;
use App\Models\CostLedger;
use App\Models\ProviderPrice;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AnthropicFakes;
use Tests\Support\PilotFakes;
use Tests\Support\RenderFakes;
use Tests\Support\ScriptedAnthropicClient;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    PilotFakes::setUp();
    PilotFakes::prices();
    PilotFakes::fakeRenderer();
});

afterEach(function (): void {
    PilotFakes::tearDown();
});

/**
 * @param  list<mixed>  $answers
 */
function fakeClaude(array $answers, bool $hasKey = true): ScriptedAnthropicClient
{
    $client = AnthropicFakes::client($answers, $hasKey);
    app()->instance(AnthropicClient::class, $client);

    return $client;
}

/**
 * The single run folder written under the output path.
 */
function exportedFolder(): string
{
    $folders = File::directories(PilotFakes::outputPath());
    expect($folders)->toHaveCount(1);

    return $folders[0];
}

describe('pipeline:animation-pilot', function (): void {
    it('prints the estimate, runs the pilot and copies the page, stills, MP4 and report', function (): void {
        $video = PilotFakes::video(PilotFakes::generatedScene('s003'));
        $client = fakeClaude([AnthropicFakes::response(AnthropicFakes::answer(), input: 6_000, output: 15_000)]);

        $this->artisan('pipeline:animation-pilot', ['video' => $video->getKey(), 'scene' => 's003', '--yes' => true])
            ->expectsOutputToContain('Estimativa da 1ª chamada: ~')
            ->expectsOutputToContain('com todas as 3 chamadas: até ~US$')
            ->expectsOutputToContain('Chamada 1/3 (inicial)')
            ->expectsOutputToContain('Tokens: entrada 6000, saída 15000; custo US$ 0.3240.')
            ->expectsOutputToContain('Render: ok')
            ->expectsOutputToContain('Cena renderizada na tentativa 1.')
            ->assertExitCode(0);

        $folder = exportedFolder();
        $report = json_decode((string) File::get($folder.'/report.json'), true);
        $files = array_map('basename', File::files($folder));
        sort($files);

        expect(basename($folder))->toStartWith($video->getKey().'-s003-')
            ->and($client->requests)->toHaveCount(1)
            ->and($files)->toHaveCount(6)
            ->and($files)->toContain('index.html', 'scene.mp4', 'report.json')
            ->and(array_values(array_filter($files, fn (string $file): bool => str_ends_with($file, '.png'))))->toHaveCount(3)
            ->and(File::get($folder.'/index.html'))->toContain('data-composition-id="generated_animation"')
            ->and(File::get($folder.'/scene.mp4'))->toStartWith('MP4-pilot-s003-')
            ->and($report['prompt_version'])->toBe(AnimationPromptBuilder::PROMPT_VERSION)
            ->and($report['model'])->toBe('claude-opus-5-5')
            ->and($report['effort'])->toBe('medium')
            ->and($report['max_tokens'])->toBe(64_000)
            ->and((float) $report['estimate']['call_ceiling_usd'])->toBeGreaterThan(1.28)->toBeLessThan(1.4)
            ->and($report['success'])->toBeTrue()
            ->and($report['successful_attempt'])->toBe(1)
            ->and($report['usage']['input_tokens'])->toBe(6_000)
            ->and($report['usage']['output_tokens'])->toBe(15_000)
            ->and($report['cost_usd'])->toBe('0.3240')
            ->and($report['attempts'])->toHaveCount(1)
            ->and($report['attempts'][0]['cost_ledger_ids'])->toHaveCount(2)
            ->and($report['attempts'][0]['static_checks'])->toBe(['ok' => true, 'errors' => []])
            ->and($report['attempts'][0]['lint']['ok'])->toBeTrue()
            ->and($report['attempts'][0]['render']['ok'])->toBeTrue()
            ->and($report['scene']['brief'])->toBe('A safety brake whose spring-loaded teeth bite into the guide rail.')
            ->and($report['estimate']['first_call']['output_tokens'])->toBe(24_000)
            ->and(CostLedger::query()->count())->toBe(2);

        foreach (File::allFiles($folder) as $file) {
            expect(File::get($file->getPathname()))->not->toContain(AnthropicFakes::KEY);
        }
    });

    it('asks for confirmation and sends nothing when declined', function (): void {
        $video = PilotFakes::video(PilotFakes::generatedScene('s003'));
        $client = fakeClaude([AnthropicFakes::answer()]);

        expect(AnimationPilotCommand::CONFIRMATION)->toContain('entra no orçamento deste vídeo');

        $this->artisan('pipeline:animation-pilot', ['video' => $video->getKey(), 'scene' => 's003'])
            ->expectsOutputToContain('entra no orçamento dele')
            ->expectsConfirmation(AnimationPilotCommand::CONFIRMATION, 'no')
            ->expectsOutput('Cancelado: nada foi enviado ao Claude.')
            ->assertExitCode(0);

        expect($client->requests)->toBe([])
            ->and(CostLedger::query()->count())->toBe(0)
            ->and(File::isDirectory(PilotFakes::outputPath()))->toBeFalse();
    });

    it('says in its help that the calls count against the video budget', function (): void {
        $command = $this->app->make(Kernel::class)->all()['pipeline:animation-pilot'];

        expect($command->getDescription())->toContain('o custo entra no orçamento do vídeo')
            ->and($command->getDefinition()->getArgument('video')->getDescription())->toContain('count against its budget');
    });

    it('exports the report and prints the totals when an unexpected error ends the run, then exits 1', function (): void {
        $video = PilotFakes::video(PilotFakes::generatedScene('s003'));
        PilotFakes::fakeRenderer(lint: fn (): mixed => throw new RuntimeException('disk exploded'));
        fakeClaude([AnthropicFakes::response(AnthropicFakes::answer(), input: 6_000, output: 15_000), AnthropicFakes::answer()]);

        $this->artisan('pipeline:animation-pilot', ['video' => $video->getKey(), 'scene' => 's003', '--yes' => true])
            ->expectsOutputToContain('Total: 1 chamada(s), entrada 6000 tokens, saída 15000 tokens, US$ 0.3240')
            ->expectsOutputToContain('O piloto parou num erro inesperado: Erro inesperado (RuntimeException): disk exploded')
            ->assertExitCode(1);

        $report = json_decode((string) File::get(exportedFolder().'/report.json'), true);

        expect($report['success'])->toBeFalse()
            ->and($report['stopped'])->toBe('Erro inesperado (RuntimeException): disk exploded')
            ->and($report['cost_usd'])->toBe('0.3240')
            ->and($report['attempts'])->toHaveCount(1)
            ->and($report['attempts'][0]['cost_ledger_ids'])->toHaveCount(2)
            ->and($report['files'])->toBe(['index.html', 'report.json'])
            ->and(CostLedger::query()->count())->toBe(2);
    });

    it('takes --brief and --layout for a scene of any type', function (): void {
        $video = PilotFakes::video();
        $client = fakeClaude([AnthropicFakes::answer()]);

        $this->artisan('pipeline:animation-pilot', ['video' => $video->getKey(), 'scene' => 's005', '--brief' => 'A cutaway of a modern shaft with the machinery labelled.', '--layout' => 'right', '--yes' => true])
            ->assertExitCode(0);

        expect($client->requests[0]->user)->toContain('A cutaway of a modern shaft with the machinery labelled.')
            ->and($client->requests[0]->user)->toContain('Layout: right');
    });

    it('exits non-zero when every attempt fails, and keeps the last page', function (): void {
        $video = PilotFakes::video(PilotFakes::generatedScene('s003'));
        $bad = str_replace(GeneratedPage::GUARD_SCRIPT, '', AnthropicFakes::page());
        fakeClaude([AnthropicFakes::answer($bad), AnthropicFakes::answer($bad), AnthropicFakes::answer($bad)]);

        $this->artisan('pipeline:animation-pilot', ['video' => $video->getKey(), 'scene' => 's003', '--yes' => true])
            ->expectsOutputToContain('Checagem estática: 1 problema(s): guard_script')
            ->expectsOutput('Nenhuma das 3 tentativas renderizou a cena.')
            ->assertExitCode(1);

        $folder = exportedFolder();
        $report = json_decode((string) File::get($folder.'/report.json'), true);

        expect(File::get($folder.'/index.html'))->toBe($bad)
            ->and($report['success'])->toBeFalse()
            ->and($report['attempts'])->toHaveCount(3)
            ->and($report['attempts'][2]['errors'][0])->toStartWith('[guard_script]')
            ->and($report['files'])->toBe(['index.html', 'report.json']);
    });

    it('exits non-zero at a refusal, after recording its tokens', function (): void {
        $video = PilotFakes::video(PilotFakes::generatedScene('s003'));
        fakeClaude([AnthropicFailure::refusal(new AnthropicUsage(2_000, 30))]);

        $this->artisan('pipeline:animation-pilot', ['video' => $video->getKey(), 'scene' => 's003', '--yes' => true])
            ->expectsOutputToContain('O piloto parou: O Claude recusou o pedido')
            ->assertExitCode(1);

        expect(CostLedger::query()->count())->toBe(2);
    });

    it('refuses before any call', function (Closure $arrange, string $message): void {
        $video = PilotFakes::video(PilotFakes::generatedScene('s003'));
        $client = fakeClaude([AnthropicFakes::answer()]);
        $arrange($video);

        $this->artisan('pipeline:animation-pilot', ['video' => $video->getKey(), 'scene' => 's003', '--yes' => true])
            ->expectsOutputToContain($message)
            ->assertExitCode(1);

        expect($client->requests)->toBe([])
            ->and(CostLedger::query()->count())->toBe(0);
    })->with([
        'no key' => [fn () => fakeClaude([], hasKey: false), 'ANTHROPIC_API_KEY não está configurada no .env'],
        'no price' => [fn () => ProviderPrice::query()->where('sku', 'claude-opus-5-5-output')->get()->each(fn (ProviderPrice $price) => $price->delete()), 'Sem preço vigente anthropic/claude-opus-5-5-output'],
        'no renderer token' => [fn () => config()->set('services.renderer.token', ''), 'RENDERER_TOKEN não está configurado'],
        'renderer down' => [fn () => RenderFakes::fakeService(healthy: false), 'O renderer não está pronto'],
        'no three.js (no /lint)' => [fn () => RenderFakes::fakeService(three: null), 'O renderer não tem o three.js (/health sem «three»)'],
        'no guard.js' => [fn () => File::delete(PilotFakes::templatesPath().'/generated_animation/landscape/guard.js'), 'Os templates do renderer não têm generated_animation/landscape/guard.js'],
        'invalid effort' => [fn () => config()->set('pipeline.animation.effort', 'extreme'), 'ANIMATION_EFFORT inválido («extreme»): use low, medium, high, xhigh.'],
        'invalid max tokens' => [fn () => config()->set('pipeline.animation.max_tokens', 'abc'), 'ANIMATION_MAX_TOKENS inválido («abc»): use um número inteiro de 1000 a 128000.'],
        'max tokens too high' => [fn () => config()->set('pipeline.animation.max_tokens', '200000'), 'ANIMATION_MAX_TOKENS inválido («200000»)'],
        'invalid estimated output' => [fn () => config()->set('pipeline.animation.estimated_output_tokens', '0'), 'ANIMATION_ESTIMATED_OUTPUT_TOKENS inválido («0»)'],
    ]);

    it('prints the effort, the output cap and the ceiling of one call next to the estimate', function (): void {
        $video = PilotFakes::video(PilotFakes::generatedScene('s003'));
        config()->set('pipeline.animation.effort', 'xhigh');
        config()->set('pipeline.animation.max_tokens', '100000');
        fakeClaude([AnthropicFakes::answer()]);

        // 100 000 tokens of output at US$ 20 per 1M = 2.0000, plus the input (about 6 000 tokens = 0.02…).
        $this->artisan('pipeline:animation-pilot', ['video' => $video->getKey(), 'scene' => 's003', '--yes' => true])
            ->expectsOutputToContain('Modelo claude-opus-5-5, effort xhigh, máx. 100000 tokens de saída por chamada, até 3 chamadas, prompt animation-pilot.4.')
            ->expectsOutputToContain('Estimativa da 1ª chamada: ~')
            ->expectsOutputToContain('Teto de uma chamada (entrada estimada + 100000 tokens de saída ao preço de saída): US$ 2.0')
            ->assertExitCode(0);
    });

    it('sends the configured effort and output cap to the API', function (): void {
        $video = PilotFakes::video(PilotFakes::generatedScene('s003'));
        config()->set('pipeline.animation.effort', 'low');
        config()->set('pipeline.animation.max_tokens', '40000');
        $client = fakeClaude([AnthropicFakes::answer()]);

        $this->artisan('pipeline:animation-pilot', ['video' => $video->getKey(), 'scene' => 's003', '--yes' => true])->assertExitCode(0);

        expect($client->requests[0]->effort)->toBe('low')
            ->and($client->requests[0]->maxTokens)->toBe(40_000);
    });

    it('refuses an unknown video and a scene without brief', function (): void {
        $client = fakeClaude([AnthropicFakes::answer()]);

        $this->artisan('pipeline:animation-pilot', ['video' => '019af3c2-0000-7000-8000-000000000000', 'scene' => 's003', '--yes' => true])
            ->expectsOutput('Vídeo 019af3c2-0000-7000-8000-000000000000 não encontrado.')
            ->assertExitCode(1);

        $this->artisan('pipeline:animation-pilot', ['video' => PilotFakes::video()->getKey(), 'scene' => 's005', '--yes' => true])
            ->expectsOutput('A cena s005 não é «generated_animation»: informe o brief com --brief="…".')
            ->assertExitCode(1);

        expect($client->requests)->toBe([]);
    });
});
