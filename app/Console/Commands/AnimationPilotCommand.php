<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Animations\Claude\AnimationCost;
use App\Domain\Animations\Claude\AnthropicClient;
use App\Domain\Animations\Pilot\AnimationPilot;
use App\Domain\Animations\Pilot\AnimationPilotException;
use App\Domain\Animations\Pilot\AnimationPilotExport;
use App\Domain\Animations\Pilot\AnimationPilotFolder;
use App\Domain\Animations\Pilot\AnimationPromptBuilder;
use App\Domain\Animations\Pilot\AnimationSceneLoader;
use App\Domain\Animations\Pilot\PilotInterrupted;
use App\Domain\Render\RendererClient;
use App\Domain\Render\RendererException;
use App\Exceptions\MissingPriceException;
use App\Models\Video;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/**
 * Animation pilot (decision 110, etapa 1): Claude writes the HyperFrames page of one scene of an existing video, which
 * is checked, linted, captured (3 stills) and rendered; failures of the page go back to Claude, at most
 * `pipeline.animation.max_attempts` calls ({@see AnimationPilot}).
 *
 * Before paying: the Anthropic key, the prices (`anthropic` / `<model>-input|output`), the renderer (`/health` with
 * HyperFrames and three.js — an image without three.js has no `/lint` either —, the token, the T24b guard.js) and
 * the scene (finished audio, a brief) are checked; the estimate of the first call and of a run that uses every
 * attempt is printed and confirmed (unless `--yes`). Each call's real usage is recorded in `cost_ledger` with the
 * video (no step), so it counts against the video's budget. The outcome is copied to
 * `spikes/generated/<video>-<scene>-<Ymd-His>/` (`index.html`, the stills, the MP4, `report.json`), also when the run
 * ends on an unexpected error after a paid call. Exits non-zero when no attempt rendered.
 */
final class AnimationPilotCommand extends Command
{
    public const string CONFIRMATION = 'Chamar o Claude agora? Cada chamada é cobrada pela Anthropic e entra no orçamento deste vídeo.';

    /** @var string */
    protected $signature = 'pipeline:animation-pilot
        {video : UUID of the video (the calls count against its budget)}
        {scene : Scene id, e.g. s003}
        {--brief= : What to animate (20–1500 characters); default: params.brief of a generated_animation scene}
        {--layout= : full or right; default: params.layout, else full}
        {--yes : Do not ask for confirmation before paying for the calls}';

    /** @var string */
    protected $description = 'Piloto da animação sob medida: o Claude escreve a cena em HyperFrames (decisão 110); é cobrado e o custo entra no orçamento do vídeo';

    public function handle(
        AnthropicClient $client,
        AnimationSceneLoader $loader,
        AnimationPilot $pilot,
        AnimationCost $cost,
        AnimationPilotFolder $folder,
        AnimationPilotExport $export,
        RendererClient $renderer,
    ): int {
        if (! $client->hasApiKey()) {
            $this->error('ANTHROPIC_API_KEY não está configurada no .env; nada foi enviado ao Claude.');

            return self::FAILURE;
        }

        $video = Video::query()->find((string) $this->argument('video'));
        if (! $video instanceof Video) {
            $this->error(sprintf('Vídeo %s não encontrado.', (string) $this->argument('video')));

            return self::FAILURE;
        }

        $brief = $this->option('brief');
        $layout = $this->option('layout');

        try {
            AnimationPilot::assertConfigured();
            $cost->assertPriced(AnimationPilot::model());
            $folder->assertReady();
            $this->assertRenderer($renderer);
            $scene = $loader->load($video, (string) $this->argument('scene'), is_string($brief) ? $brief : null, is_string($layout) && $layout !== '' ? $layout : null);
            $estimate = $pilot->estimate($scene);
        } catch (AnimationPilotException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (MissingPriceException $exception) {
            $this->error(sprintf('Sem preço vigente %s/%s em Cadastros → Preços; nada foi enviado ao Claude.', $exception->provider, $exception->sku));

            return self::FAILURE;
        } catch (InvalidArgumentException) {
            $this->error(sprintf('Os preços vigentes %s/%s-input e -output devem ser por tokens (ex.: 1M tokens); nada foi enviado ao Claude.', AnimationCost::PROVIDER, AnimationPilot::model()));

            return self::FAILURE;
        }

        $this->info(sprintf('Cena %s do vídeo %s: %s s (%d quadros a %d fps), layout %s, %d palavras.', $scene->sceneId, $video->getKey(), $scene->durationSeconds, $scene->frames, $scene->fps, $scene->layout, count($scene->words)));
        if ($scene->standaloneTiming) {
            $this->warn('Outras cenas do vídeo ainda não têm áudio: a duração foi calculada só com o áudio desta cena (mais a cauda).');
        }
        $this->info('Brief: '.$scene->brief);
        $this->info(sprintf(
            'Modelo %s, effort %s, máx. %d tokens de saída por chamada, até %d chamadas, prompt %s.',
            AnimationPilot::model(),
            AnimationPilot::effort(),
            AnimationPilot::maxTokens(),
            AnimationPilot::maxAttempts(),
            AnimationPromptBuilder::PROMPT_VERSION,
        ));
        $this->info(sprintf(
            'Estimativa da 1ª chamada: ~%d tokens de entrada + ~%d de saída = US$ %s; com todas as %d chamadas: até ~US$ %s.',
            $estimate['first']->inputTokens,
            $estimate['first']->outputTokens,
            $estimate['first_usd'],
            AnimationPilot::maxAttempts(),
            $estimate['worst_usd'],
        ));
        $this->info(sprintf(
            'Teto de uma chamada (entrada estimada + %d tokens de saída ao preço de saída): US$ %s.',
            AnimationPilot::maxTokens(),
            $estimate['ceiling_usd'],
        ));
        $this->info('O custo real de cada chamada é registrado no cost_ledger com este vídeo e entra no orçamento dele.');

        if (! $this->option('yes') && ! $this->confirm(self::CONFIRMATION, false)) {
            $this->info('Cancelado: nada foi enviado ao Claude.');

            return self::SUCCESS;
        }

        $interrupted = null;

        try {
            $run = $pilot->run($scene, function (string $line): void {
                $this->line($line);
            });
        } catch (PilotInterrupted $exception) {
            $interrupted = $exception;
            $run = $exception->run;
        }

        try {
            $exported = $export->export($scene, $run, $estimate);
        } catch (Throwable $exception) {
            $this->error('Não foi possível copiar o resultado: '.$exception->getMessage());
            $exported = null;
        }

        $this->info(sprintf(
            'Total: %d chamada(s), entrada %d tokens, saída %d tokens, US$ %s (registrado no cost_ledger).',
            count($run->attempts),
            $run->usage()->billedInputTokens(),
            $run->usage()->outputTokens,
            $run->costUsd(),
        ));

        if ($exported !== null) {
            $this->info(sprintf('Arquivos em %s: %s.', $exported['directory'], implode(', ', $exported['files'])));
        }

        if ($interrupted !== null) {
            $this->error('O piloto parou num erro inesperado: '.$interrupted->getMessage());

            return self::FAILURE;
        }

        $successful = $run->successful();

        if ($successful === null) {
            $this->error($run->stopped !== null
                ? 'O piloto parou: '.$run->stopped
                : sprintf('Nenhuma das %d tentativas renderizou a cena.', count($run->attempts)));

            return self::FAILURE;
        }

        $this->info(sprintf('Cena renderizada na tentativa %d.', $successful->number));

        return self::SUCCESS;
    }

    /**
     * @throws AnimationPilotException
     */
    private function assertRenderer(RendererClient $renderer): void
    {
        if (! $renderer->hasToken()) {
            throw new AnimationPilotException('RENDERER_TOKEN não está configurado; nada foi enviado ao Claude.');
        }

        try {
            $health = $renderer->health();
        } catch (RendererException $exception) {
            throw new AnimationPilotException('Renderer indisponível ('.$exception->getMessage().'): suba o serviço com «docker compose up -d renderer»; nada foi enviado ao Claude.');
        }

        if (! $health->ok || $health->hyperframes === null) {
            throw new AnimationPilotException('O renderer não está pronto (/health sem ok ou sem HyperFrames); nada foi enviado ao Claude.');
        }

        if ($health->three === null) {
            throw new AnimationPilotException('O renderer não tem o three.js (/health sem «three»): é uma imagem anterior à T24b, sem /lint nem páginas geradas, ou os arquivos do three.js não conferem. Reconstrua o renderer (docker compose build renderer) e suba de novo; nada foi enviado ao Claude.');
        }
    }
}
