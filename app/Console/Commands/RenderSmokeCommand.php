<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Render\RendererClient;
use App\Domain\Render\RendererException;
use App\Domain\Render\RenderRequest;
use App\Domain\Render\RenderStatus;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * End-to-end check of the render service (T11): copies `renderer/fixtures/smoke` to
 * `renders/smoke-<YmdHis>/composition/` on the `local` disk (the service's MEDIA_ROOT), submits a 3 s 1080p30 render
 * to `renders/smoke-<YmdHis>/smoke.mp4`, polls until it finishes, and prints the output path, size, duration and a
 * `docker compose cp` line. Costs nothing (local render).
 */
final class RenderSmokeCommand extends Command
{
    private const string DISK = 'local';

    private const string FIXTURE = 'renderer/fixtures/smoke';

    /** @var string */
    protected $signature = 'pipeline:render-smoke
        {--timeout=180 : Seconds to wait for the render}
        {--quality=draft : HyperFrames quality: draft, looks, delivery, standard or high}
        {--title=Video Pipeline : Title shown in the smoke video}';

    /** @var string */
    protected $description = 'Renderiza a composição de teste no serviço renderer (HyperFrames) e mostra o resultado';

    public function handle(RendererClient $client): int
    {
        $timeout = filter_var($this->option('timeout'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 5, 'max_range' => 3600]]);
        $quality = $this->option('quality');
        $title = trim((string) $this->option('title'));

        if ($timeout === false) {
            $this->error('--timeout deve ser um número de segundos entre 5 e 3600.');

            return self::FAILURE;
        }
        if (! is_string($quality) || ! in_array($quality, RenderRequest::QUALITIES, true)) {
            $this->error('--quality deve ser uma destas: '.implode(', ', RenderRequest::QUALITIES).'.');

            return self::FAILURE;
        }
        if (! $client->hasToken()) {
            $this->error('RENDERER_TOKEN não está configurado no .env; nada foi enviado ao renderer.');

            return self::FAILURE;
        }

        try {
            $health = $client->health();
        } catch (RendererException $exception) {
            $this->error('Serviço renderer indisponível: '.$exception->getMessage());

            return self::FAILURE;
        }
        $this->line(sprintf(
            'Renderer: hyperframes %s · ffmpeg %s · %s',
            $health->hyperframes ?? '?', $health->ffmpeg ?? '?', $health->chromium ?? 'chromium ?',
        ));
        if (! $health->ok) {
            $this->warn('O renderer respondeu, mas sem todas as versões (hyperframes, ffmpeg, chromium); tentando mesmo assim.');
        }

        $id = 'smoke-'.CarbonImmutable::now('UTC')->format('YmdHis');
        $directory = "renders/{$id}";
        $compositionDir = "{$directory}/composition";
        try {
            $this->copyFixture($compositionDir);
        } catch (RuntimeException $exception) {
            $this->error('Não foi possível copiar a composição de teste: '.$exception->getMessage());

            return self::FAILURE;
        }

        $request = new RenderRequest(
            id: $id,
            compositionDir: $compositionDir,
            output: "{$directory}/smoke.mp4",
            fps: 30,
            quality: $quality,
            videoBitrate: '8M',
            variables: ['title' => $title !== '' ? $title : 'Video Pipeline'],
        );

        $startedAt = microtime(true);
        try {
            $status = $client->submit($request);
            $this->info("Render {$id} enviado ({$status->status}).");
            $status = $this->waitFor($client, $id, $status, $timeout);
        } catch (RendererException $exception) {
            $this->error('Falha ao falar com o renderer: '.$exception->getMessage());

            return self::FAILURE;
        }
        $elapsed = microtime(true) - $startedAt;

        if ($status === null) {
            $this->error("O render {$id} não terminou em {$timeout} s; consulte de novo mais tarde (GET /renders/{$id}).");

            return self::FAILURE;
        }

        if (! $status->isDone()) {
            $this->error("O render {$id} falhou: ".($status->error ?? 'sem mensagem'));
            foreach ($status->logTail as $line) {
                $this->line('  '.$line);
            }

            return self::FAILURE;
        }

        $output = $status->output ?? $request->output;
        $this->info(sprintf('Render concluído em %.1f s.', $elapsed));
        $this->line('Arquivo: '.$output.' (disco local)');
        $this->line(sprintf('Tamanho: %s bytes (%.2f MB)', number_format($status->sizeBytes ?? 0, 0, ',', '.'), ($status->sizeBytes ?? 0) / 1_048_576));
        $this->line('Duração: '.($status->durationMs !== null ? sprintf('%.2f s', $status->durationMs / 1000) : 'desconhecida'));
        $this->line('Copiar para o host: docker compose cp app:'.Storage::disk(self::DISK)->path($output).' ./smoke.mp4');

        return self::SUCCESS;
    }

    /**
     * Copies the fixture files (not `_vendor/`, which the service writes) to the disk.
     *
     * @throws RuntimeException when a file cannot be written (the `local` disk does not throw)
     */
    private function copyFixture(string $directory): void
    {
        $source = base_path(self::FIXTURE);
        $disk = Storage::disk(self::DISK);

        foreach (File::allFiles($source) as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());
            if (str_starts_with($relative, '_vendor/')) {
                continue;
            }
            if (! $disk->put("{$directory}/{$relative}", $file->getContents())) {
                throw new RuntimeException("could not write {$directory}/{$relative} on the local disk");
            }
        }
    }

    /**
     * Polls once per second, at most `$timeoutSeconds` times; null when the job has not finished by then.
     *
     * @throws RendererException
     */
    private function waitFor(RendererClient $client, string $id, RenderStatus $status, int $timeoutSeconds): ?RenderStatus
    {
        $lastShown = null;

        for ($poll = 0; ! $status->isFinished(); $poll++) {
            if ($poll >= $timeoutSeconds) {
                return null;
            }
            Sleep::for(1)->second();
            $status = $client->status($id);

            $shown = $status->status.($status->progress !== null ? sprintf(' %d%%', (int) round($status->progress * 100)) : '');
            if ($shown !== $lastShown) {
                $this->line('  '.$shown);
                $lastShown = $shown;
            }
        }

        return $status;
    }
}
