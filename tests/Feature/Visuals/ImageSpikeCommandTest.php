<?php

declare(strict_types=1);

use App\Console\Commands\ImageSpikeCommand;
use App\Models\CostLedger;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\VisualFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config()->set('services.gemini.key', 'AIza-test-spike');
});

it('shows the estimate, generates after confirmation and saves the image with its shape and size', function (): void {
    VisualFakes::price();
    VisualFakes::fakeApi(fn (): mixed => VisualFakes::stepsImage(VisualFakes::png(40, 71)));
    $this->travelTo(now()->setDate(2026, 12, 5)->setTime(20, 30, 15)->utc());

    $this->artisan('pipeline:image-spike', ['prompt' => 'A tall elevator shaft', '--aspect' => '9:16'])
        ->expectsOutput('Modelo gemini-nano-banana-2.1, proporção 9:16, tamanho 1K.')
        ->expectsOutput('Custo estimado: US$ 0.0336 (preço 0.033600 por image).')
        ->expectsConfirmation(ImageSpikeCommand::CONFIRMATION, 'yes')
        ->expectsOutput('Campos presentes na resposta: steps[user_input], steps[model_output], steps[model_output].content[text], steps[model_output].content[image].')
        ->expectsOutputToContain('Imagem: 40×71, image/png')
        ->expectsOutputToContain('spikes/images/20261205-173015/image.png')
        ->expectsOutputToContain('Para copiar para o host: docker compose cp app:')
        ->assertSuccessful();

    Storage::disk('local')->assertExists('spikes/images/20261205-173015/image.png');
    Http::assertSent(fn (Request $request): bool => $request['input'] === 'A tall elevator shaft'
        && $request['response_format']['aspect_ratio'] === '9:16'
        && $request['response_format']['image_size'] === '1K');
    expect(CostLedger::query()->count())->toBe(0);
});

it('sends nothing when the confirmation is declined', function (): void {
    VisualFakes::price();
    Http::fake();

    $this->artisan('pipeline:image-spike', ['prompt' => 'A tall elevator shaft'])
        ->expectsConfirmation(ImageSpikeCommand::CONFIRMATION, 'no')
        ->expectsOutput('Cancelado: nenhuma imagem foi gerada.')
        ->assertSuccessful();

    Http::assertNothingSent();
});

it('says when there is no price and still runs with --force', function (): void {
    VisualFakes::fakeApi();

    $this->artisan('pipeline:image-spike', ['prompt' => 'A tall elevator shaft', '--force' => true])
        ->expectsOutput('Custo estimado: indisponível — sem preço vigente google/gemini-nano-banana-2.1-1k em Preços.')
        ->expectsOutput('Campos presentes na resposta: output_image, output_image.data, output_image.mime_type.')
        ->assertSuccessful();

    expect(VisualFakes::requests())->toHaveCount(1);
});

it('refuses without a key or with invalid options, before any request', function (array $arguments, ?string $key, string $error): void {
    config()->set('services.gemini.key', $key);
    Http::fake();

    $this->artisan('pipeline:image-spike', ['prompt' => 'A tall elevator shaft', '--force' => true, ...$arguments])
        ->expectsOutput($error)
        ->assertFailed();

    Http::assertNothingSent();
})->with([
    'no key' => [[], '', 'GEMINI_API_KEY não está configurada no .env; nada foi enviado à Gemini.'],
    'aspect' => [['--aspect' => 'square'], 'AIza-test-spike', '--aspect deve ter o formato largura:altura, por exemplo 16:9 ou 9:16.'],
    'size' => [['--size' => '8K'], 'AIza-test-spike', '--size deve ser um destes valores: 1K, 2K, 4K.'],
    'prompt' => [['prompt' => '  '], 'AIza-test-spike', 'Informe um prompt.'],
]);

it('reports a refusal or an API error without the key', function (): void {
    VisualFakes::fakeApi(fn (): mixed => VisualFakes::refusal('Not allowed.'));

    $this->artisan('pipeline:image-spike', ['prompt' => 'A tall elevator shaft', '--force' => true])
        ->expectsOutput('Falha ao gerar a imagem: Gemini (blocked): Not allowed.')
        ->doesntExpectOutputToContain('AIza-test-spike')
        ->assertFailed();

    expect(Storage::disk('local')->allFiles())->toBe([]);
});
