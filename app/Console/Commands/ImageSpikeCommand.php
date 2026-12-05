<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Visuals\Gemini\GeminiBlocked;
use App\Domain\Visuals\Gemini\GeminiException;
use App\Domain\Visuals\Gemini\GeminiImageClient;
use App\Domain\Visuals\Gemini\GeminiUsage;
use App\Domain\Visuals\ImageCost;
use App\Exceptions\MissingPriceException;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Gemini image spike (decision 72): generates one image from a prompt exactly as given (no channel style), to check
 * the API shape, the aspect ratios (`9:16` is not in the docs) and the quality.
 *
 * Shows the estimated cost by tokens (decision 88: image / thinking / input, prices `google` /
 * `<model>-output-image`, `-output-text`, `-input`), asks for confirmation unless `--force`, saves the image under
 * `spikes/images/<YYYYmmdd-His>/` on disk `local` (display timezone), and prints which parts of the response were
 * present, the `usage` fields and the parsed tokens, the real cost (computed, not recorded), the image size and a
 * `docker compose cp` line. Writes no `cost_ledger` row.
 */
final class ImageSpikeCommand extends Command
{
    private const string DISK = 'local';

    public const string CONFIRMATION = 'Gerar a imagem agora? Isso é cobrado pela Google.';

    private const array PART_LABELS = [
        ImageCost::PART_IMAGE => 'imagem',
        ImageCost::PART_TEXT => 'raciocínio + texto',
        ImageCost::PART_INPUT => 'entrada',
    ];

    /** @var string */
    protected $signature = 'pipeline:image-spike
        {prompt : Prompt sent as is}
        {--aspect=16:9 : Aspect ratio, e.g. 16:9 or 9:16}
        {--size=1K : Image size: 1K, 2K or 4K}
        {--thinking= : Thinking level: minimal, medium or high (default: config, else the model default)}
        {--force : Do not ask for confirmation before paying for the image}';

    /** @var string */
    protected $description = 'Gera uma imagem de teste com a Gemini (decisão 72); é cobrada';

    public function handle(GeminiImageClient $client, ImageCost $cost): int
    {
        if (! $client->hasApiKey()) {
            $this->error('GEMINI_API_KEY não está configurada no .env; nada foi enviado à Gemini.');

            return self::FAILURE;
        }

        $prompt = trim((string) $this->argument('prompt'));
        $aspect = (string) $this->option('aspect');
        $size = (string) $this->option('size');
        $thinking = is_string($this->option('thinking')) && $this->option('thinking') !== '' ? $this->option('thinking') : null;

        if ($thinking !== null && ! in_array($thinking, GeminiImageClient::THINKING_LEVELS, true)) {
            $this->error('--thinking deve ser minimal, medium ou high.');

            return self::FAILURE;
        }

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

        $this->info(sprintf(
            'Modelo %s, proporção %s, tamanho %s, raciocínio %s.',
            $client->model,
            $aspect,
            $size,
            $thinking ?? $client->thinkingLevel ?? 'padrão do modelo',
        ));
        $this->showCost('Custo estimado', $cost, $client->model, GeminiUsage::estimate($size));

        if (! $this->option('force') && ! $this->confirm(self::CONFIRMATION, false)) {
            $this->info('Cancelado: nenhuma imagem foi gerada.');

            return self::SUCCESS;
        }

        $started = hrtime(true);

        try {
            $image = $client->generate($prompt, $aspect, $size, null, $thinking);
        } catch (GeminiException $exception) {
            $this->error('Falha ao gerar a imagem: '.$exception->getMessage());

            if ($exception->usage !== null) {
                $this->showUsage($exception->usage);
                $billed = ! $exception instanceof GeminiBlocked || $exception->usage->hasOutputTokens();
                $this->showCost($billed ? 'Custo real (calculado, não registrado)' : 'Custo (não cobrado)', $cost, $client->model, $exception->usage);
            }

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
        $this->showUsage($image->usage);
        $this->showCost('Custo real (calculado, não registrado)', $cost, $client->model, $image->usage);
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

    private function showUsage(GeminiUsage $usage): void
    {
        $this->info('Campos de usage: '.($usage->rawShape === [] ? '— (resposta sem usage)' : implode(', ', $usage->rawShape)).'.');
        $this->info(sprintf(
            'Tokens: entrada %d, imagem %d, texto + raciocínio %d (raciocínio %d)%s.',
            $usage->inputTokens,
            $usage->imageOutputTokens,
            $usage->textOutputTokens,
            $usage->thoughtTokens,
            $usage->estimated ? ', estimado' : '',
        ));
    }

    private function showCost(string $label, ImageCost $cost, string $model, GeminiUsage $usage): void
    {
        try {
            $parts = $cost->breakdown($model, $usage);
        } catch (MissingPriceException $exception) {
            $this->info("{$label}: indisponível — sem preço vigente ".ImageCost::PROVIDER."/{$exception->sku} em Preços.");

            return;
        } catch (InvalidArgumentException) {
            $this->info("{$label}: indisponível — os preços vigentes ".ImageCost::PROVIDER.'/'.strtolower($model).'-* devem ser por tokens.');

            return;
        }

        $total = $cost->costOf($model, $usage);
        $details = array_map(
            fn (array $part): string => sprintf('%s %d tokens = US$ %s', self::PART_LABELS[$part['part']] ?? $part['part'], $part['tokens'], $part['cost_usd']),
            $parts,
        );

        $this->info(sprintf('%s: US$ %s (%s).', $label, $total, $details === [] ? 'sem tokens' : implode('; ', $details)));
    }

    private function displayTimezone(): string
    {
        $timezone = config('app.display_timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'America/Sao_Paulo';
    }
}
