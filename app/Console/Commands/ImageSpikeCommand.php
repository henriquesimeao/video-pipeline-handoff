<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Costs\CostEstimator;
use App\Domain\Visuals\Gemini\GeminiException;
use App\Domain\Visuals\Gemini\GeminiImageClient;
use App\Domain\Visuals\SceneImageGenerator;
use App\Exceptions\MissingPriceException;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Gemini image spike (decision 72): generates one image from a prompt exactly as given (no channel style), to check
 * the API shape, the aspect ratios (`9:16` is not in the docs) and the quality.
 *
 * Shows the estimated cost (price `google` / `<model>-<size>` per image), asks for confirmation unless `--force`,
 * saves the image under `spikes/images/<YYYYmmdd-His>/` on disk `local` (display timezone), and prints which parts of
 * the response were present, the image size and a `docker compose cp` line. Writes no `cost_ledger` row.
 */
final class ImageSpikeCommand extends Command
{
    private const string DISK = 'local';

    public const string CONFIRMATION = 'Gerar a imagem agora? Isso é cobrado pela Google.';

    /** @var string */
    protected $signature = 'pipeline:image-spike
        {prompt : Prompt sent as is}
        {--aspect=16:9 : Aspect ratio, e.g. 16:9 or 9:16}
        {--size=1K : Image size: 1K, 2K or 4K}
        {--force : Do not ask for confirmation before paying for the image}';

    /** @var string */
    protected $description = 'Gera uma imagem de teste com a Gemini (decisão 72); é cobrada';

    public function handle(GeminiImageClient $client, CostEstimator $estimator): int
    {
        if (! $client->hasApiKey()) {
            $this->error('GEMINI_API_KEY não está configurada no .env; nada foi enviado à Gemini.');

            return self::FAILURE;
        }

        $prompt = trim((string) $this->argument('prompt'));
        $aspect = (string) $this->option('aspect');
        $size = (string) $this->option('size');

        if ($prompt === '') {
            $this->error('Informe um prompt.');

            return self::FAILURE;
        }

        if (preg_match('/^[1-9]\d?:[1-9]\d?$/', $aspect) !== 1) {
            $this->error('--aspect deve ter o formato largura:altura, por exemplo 16:9 ou 9:16.');

            return self::FAILURE;
        }

        if (! in_array($size, GeminiImageClient::SIZES, true)) {
            $this->error('--size deve ser um destes valores: '.implode(', ', GeminiImageClient::SIZES).'.');

            return self::FAILURE;
        }

        $sku = strtolower($client->model.'-'.$size);
        $this->info(sprintf('Modelo %s, proporção %s, tamanho %s.', $client->model, $aspect, $size));
        $this->info('Custo estimado: '.$this->estimate($estimator, $sku).'.');

        if (! $this->option('force') && ! $this->confirm(self::CONFIRMATION, false)) {
            $this->info('Cancelado: nenhuma imagem foi gerada.');

            return self::SUCCESS;
        }

        $started = hrtime(true);

        try {
            $image = $client->generate($prompt, $aspect, $size);
        } catch (GeminiException $exception) {
            $this->error('Falha ao gerar a imagem: '.$exception->getMessage());

            return self::FAILURE;
        }

        $wallSeconds = (hrtime(true) - $started) / 1_000_000_000;
        $directory = 'spikes/images/'.CarbonImmutable::now($this->displayTimezone())->format('Ymd-His');
        $path = "{$directory}/image.{$image->extension()}";
        $disk = Storage::disk(self::DISK);

        if (! $disk->put($path, $image->bytes)) {
            $this->error("Não foi possível gravar {$path}.");

            return self::FAILURE;
        }

        $this->info('Campos presentes na resposta: '.($image->responseShape === [] ? '—' : implode(', ', $image->responseShape)).'.');
        $this->info(sprintf(
            'Imagem: %d×%d, %s, %s KB, gerada em %s s.',
            $image->width,
            $image->height,
            $image->mimeType,
            number_format(strlen($image->bytes) / 1024, 1, ',', '.'),
            number_format($wallSeconds, 1, ',', '.'),
        ));
        $this->info('Arquivo: '.$disk->path($path));
        $this->info('Para copiar para o host: docker compose cp app:'.$disk->path($directory).' ./spikes/');

        return self::SUCCESS;
    }

    private function estimate(CostEstimator $estimator, string $sku): string
    {
        try {
            $price = $estimator->priceFor(SceneImageGenerator::PROVIDER, $sku);
            $cost = $estimator->estimate(SceneImageGenerator::PROVIDER, $sku, 1, expectedBase: SceneImageGenerator::UNIT_BASE);

            return "US$ {$cost} (preço {$price->unit_price_usd} por {$price->unit_type})";
        } catch (MissingPriceException) {
            return 'indisponível — sem preço vigente '.SceneImageGenerator::PROVIDER."/{$sku} em Preços";
        } catch (InvalidArgumentException) {
            return 'indisponível — o preço vigente '.SceneImageGenerator::PROVIDER."/{$sku} não é por imagem";
        }
    }

    private function displayTimezone(): string
    {
        $timezone = config('app.display_timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'America/Sao_Paulo';
    }
}
