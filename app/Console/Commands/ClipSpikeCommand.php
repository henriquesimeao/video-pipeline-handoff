<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Visuals\Gemini\GeminiException;
use App\Domain\Visuals\Gemini\GeminiVideoClient;
use App\Domain\Visuals\Gemini\Video\GeminiVideoBlocked;
use App\Domain\Visuals\Gemini\Video\GeminiVideoTimedOut;
use App\Domain\Visuals\Gemini\Video\ReferenceImage;
use App\Domain\Visuals\Gemini\Video\VideoCost;
use App\Domain\Visuals\Gemini\Video\VideoFailureContext;
use App\Domain\Visuals\Gemini\Video\VideoUsage;
use App\Enums\CharacterImageRole;
use App\Enums\CharacterKind;
use App\Exceptions\MissingPriceException;
use App\Models\Character;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Gemini Omni Flash clip spike (decision 104): one clip of a reference character from a prompt, to check the API
 * shape, the likeness with the approved references, the time and the real cost before integrating the clip mode.
 *
 * Loads the approved images of the character for the roles of `--refs` (in that order), appends the character's
 * `prompt_suffix` to the prompt, shows the parameters and the estimate by tokens (prices `google` /
 * `<model>-output-video`, `-output-text`, `-input`), asks for confirmation unless `--force`, calls the API and saves
 * under `spikes/clips/<YYYYmmdd-His>-<8 random characters>/` on disk `local` (display timezone; the suffix keeps two
 * runs in the same second apart): `clip.mp4`, `request.json` (written
 * before the call, image bytes replaced by their size and sha256) and `response.json` (video bytes replaced by
 * their length; also written for every failure after Google answered with a 2xx). Prints the response fields, the
 * `usage` fields, the tokens, the cost (real when the response had
 * `usage`, else the estimate, labelled so), the elapsed seconds and a `docker compose cp` line. A failure after a
 * 2xx answer prints the probable cost («cobrado, sem clipe utilizável»); a download that failed names the file and a
 * `curl` line to fetch it later. Writes no `cost_ledger` row.
 */
final class ClipSpikeCommand extends Command
{
    private const string DISK = 'local';

    public const string CONFIRMATION = 'Gerar o clipe agora? Isso é cobrado pela Google.';

    private const array PART_LABELS = [
        VideoCost::PART_VIDEO => 'vídeo',
        VideoCost::PART_TEXT => 'raciocínio + texto',
        VideoCost::PART_INPUT => 'entrada',
    ];

    /** @var string */
    protected $signature = 'pipeline:clip-spike
        {prompt : Scene prompt (the character\'s prompt_suffix is appended)}
        {--character= : ID or exact name of a reference character}
        {--refs=sheet,set : Roles of the approved images sent as references, in order: sheet, set, portrait_square, portrait_wide}
        {--duration=8 : Clip length in seconds, 3–15}
        {--resolution=720p : 360p, 720p or 1080p}
        {--aspect=16:9 : 16:9 or 9:16}
        {--delivery=inline : inline (store false) or uri (store true; for clips above ~4 MB)}
        {--force : Do not ask for confirmation before paying for the clip}';

    /** @var string */
    protected $description = 'Gera um clipe de teste do personagem com o Gemini Omni Flash (decisão 104); é cobrado';

    public function handle(GeminiVideoClient $client, VideoCost $cost): int
    {
        if (! $client->hasApiKey()) {
            $this->error('GEMINI_API_KEY não está configurada no .env; nada foi enviado à Gemini.');

            return self::FAILURE;
        }

        $options = $this->validatedOptions();
        if (is_string($options)) {
            $this->error($options);

            return self::FAILURE;
        }

        $character = $this->character();
        if (is_string($character)) {
            $this->error($character);

            return self::FAILURE;
        }

        $references = $this->references($character, $options['roles']);
        if (is_string($references)) {
            $this->error($references);

            return self::FAILURE;
        }

        $prompt = $this->finalPrompt($options['prompt'], $character);

        try {
            $request = $client->describeRequest($prompt, $references, $options['duration'], $options['resolution'], $options['aspect'], null, $options['delivery']);
        } catch (GeminiException $exception) {
            $this->error('Parâmetros recusados: '.$exception->getMessage());

            return self::FAILURE;
        }

        $model = $request['model'];

        $this->info(sprintf(
            'Modelo %s, %d s, %s, %s, entrega %s (store %s).',
            $model,
            $options['duration'],
            $options['resolution'],
            $options['aspect'],
            $options['delivery'],
            $request['store'] ? 'true' : 'false',
        ));
        $this->info("Personagem: {$character->name} ({$character->getKey()}).");
        $this->info('Referências, na ordem: '.($references === [] ? '—' : implode('; ', array_map(
            fn (ReferenceImage $image): string => sprintf('%s %d×%d %s %s KB', $image->label, $image->width, $image->height, $image->mimeType, $this->kilobytes(strlen($image->bytes))),
            $references,
        ))).'.');
        $this->info('Prompt: '.$prompt);
        $this->showCost('Custo estimado', $cost, $model, VideoUsage::estimate($options['duration'], $options['resolution'], count($references)));

        if (! $this->option('force') && ! $this->confirm(self::CONFIRMATION, false)) {
            $this->info('Cancelado: nenhum clipe foi gerado.');

            return self::SUCCESS;
        }

        $disk = Storage::disk(self::DISK);
        $directory = 'spikes/clips/'.CarbonImmutable::now($this->displayTimezone())->format('Ymd-His').'-'.strtolower(substr((string) Str::ulid(), -8));

        if (! $disk->put("{$directory}/request.json", $this->json($request))) {
            $this->error("Não foi possível gravar {$directory}/request.json; nada foi enviado à Gemini.");

            return self::FAILURE;
        }

        $started = hrtime(true);

        try {
            $video = $client->generate($prompt, $references, $options['duration'], $options['resolution'], $options['aspect'], $model, $options['delivery']);
        } catch (GeminiException $exception) {
            $this->error('Falha ao gerar o clipe: '.$exception->getMessage());
            $this->info(sprintf('Tempo até a falha: %s s.', $this->seconds($started)));
            $this->reportFailure($exception, $client, $cost, $model, $options, count($references), $disk, $directory);
            $this->info('Pedido gravado em: '.$disk->path("{$directory}/request.json"));

            return self::FAILURE;
        }

        $elapsed = $this->seconds($started);
        $clipPath = "{$directory}/clip.{$video->extension()}";

        if (! $disk->put($clipPath, $video->bytes) || ! $disk->put("{$directory}/response.json", $this->json($video->response))) {
            $this->error("Não foi possível gravar os arquivos em {$directory}.");

            return self::FAILURE;
        }

        $this->info('Campos presentes na resposta: '.($video->responseShape === [] ? '—' : implode(', ', $video->responseShape)).'.');
        $this->showUsage($video->usage);
        $this->showCost(
            $video->usage->isFromResponse() ? 'Custo real (calculado, não registrado)' : 'Custo estimado (resposta sem usage; não registrado)',
            $cost,
            $model,
            $video->usage,
        );
        $this->info(sprintf(
            'Clipe: %s, %s KB, gerado em %s s%s.',
            $video->mimeType,
            $this->kilobytes(strlen($video->bytes)),
            $elapsed,
            $video->filePolls > 0 ? sprintf(' (%d leituras do arquivo)', $video->filePolls) : '',
        ));

        if (! $video->isMp4()) {
            $this->warn('Os bytes não parecem um MP4 (sem a caixa ftyp): confira o arquivo.');
        }

        $this->info('Interação: '.($video->interactionId ?? '—').'.');
        $this->info('Arquivo: '.$disk->path($clipPath));
        $this->info('Para copiar para o host: docker compose cp app:'.$disk->path($directory).' ./spikes/');

        return self::SUCCESS;
    }

    /**
     * What the owner needs after a failure: for a failure after Google answered (a 2xx), the answer without media
     * in `response.json`, the tokens and the probable cost (the clip was generated and billed even without a usable
     * file) and, with `delivery: uri`, the file that can still be downloaded; for a request timeout, the estimate
     * as «pode ter sido cobrado». An error before any answer (HTTP error, connection) prints nothing extra.
     *
     * @param  array{prompt: string, roles: list<CharacterImageRole>, duration: int, resolution: string, aspect: string, delivery: string}  $options
     */
    private function reportFailure(
        GeminiException $exception,
        GeminiVideoClient $client,
        VideoCost $cost,
        string $model,
        array $options,
        int $references,
        Filesystem $disk,
        string $directory,
    ): void {
        $context = VideoFailureContext::of($exception);

        if ($context !== null && $context->response !== []) {
            if ($disk->put("{$directory}/response.json", $this->json($context->response))) {
                $this->info('Resposta (sem mídia) gravada em: '.$disk->path("{$directory}/response.json"));
            } else {
                $this->warn("Não foi possível gravar {$directory}/response.json.");
            }
        }

        if ($exception instanceof GeminiVideoBlocked) {
            if ($exception->videoUsage !== null) {
                $this->showUsage($exception->videoUsage);
                $billed = $exception->videoUsage->hasOutputTokens();
                $this->showCost($billed ? 'Custo real (calculado, não registrado)' : 'Custo (não cobrado)', $cost, $model, $exception->videoUsage);
            }
        } elseif ($context !== null) {
            $usage = $context->usage ?? VideoUsage::estimate($options['duration'], $options['resolution'], $references);
            $this->showUsage($usage);
            $this->showCost('Custo provável (cobrado, sem clipe utilizável)', $cost, $model, $usage);
        } elseif ($exception instanceof GeminiVideoTimedOut && $exception->errorCode === GeminiVideoTimedOut::REQUEST_TIMEOUT) {
            $this->showCost('Custo estimado (pode ter sido cobrado)', $cost, $model, VideoUsage::estimate($options['duration'], $options['resolution'], $references));
        }

        $fileId = $context->fileId ?? ($exception instanceof GeminiVideoTimedOut ? $exception->fileId : null);

        if ($fileId !== null) {
            $this->warn($exception instanceof GeminiVideoTimedOut
                ? "O clipe foi gerado: o arquivo files/{$fileId} pode ficar disponível depois."
                : "O clipe foi gerado, mas não foi baixado: arquivo files/{$fileId}.");
            // Single quotes on purpose: the variable stays literal for the shell, the key is never printed.
            $this->line('Para baixar depois: curl -H "x-goog-api-key: $GEMINI_API_KEY" -o clip.mp4 "'.$client->downloadUrl($fileId).'"');
        }
    }

    /**
     * The validated options, or the pt_BR error.
     *
     * @return array{prompt: string, roles: list<CharacterImageRole>, duration: int, resolution: string, aspect: string, delivery: string}|string
     */
    private function validatedOptions(): array|string
    {
        $prompt = trim((string) $this->argument('prompt'));
        $duration = (string) $this->option('duration');
        $resolution = (string) $this->option('resolution');
        $aspect = (string) $this->option('aspect');
        $delivery = (string) $this->option('delivery');

        if ($prompt === '') {
            return 'Informe um prompt.';
        }

        if (preg_match('/^\d{1,2}$/', $duration) !== 1
            || (int) $duration < GeminiVideoClient::MIN_DURATION_SECONDS
            || (int) $duration > GeminiVideoClient::MAX_DURATION_SECONDS) {
            return sprintf('--duration deve ser um número inteiro de segundos entre %d e %d.', GeminiVideoClient::MIN_DURATION_SECONDS, GeminiVideoClient::MAX_DURATION_SECONDS);
        }

        if (! in_array($resolution, GeminiVideoClient::RESOLUTIONS, true)) {
            return '--resolution deve ser um destes valores: '.implode(', ', GeminiVideoClient::RESOLUTIONS).'.';
        }

        if (! in_array($aspect, GeminiVideoClient::ASPECT_RATIOS, true)) {
            return '--aspect deve ser um destes valores: '.implode(', ', GeminiVideoClient::ASPECT_RATIOS).'.';
        }

        if (! in_array($delivery, GeminiVideoClient::DELIVERIES, true)) {
            return '--delivery deve ser um destes valores: '.implode(', ', GeminiVideoClient::DELIVERIES).'.';
        }

        $roles = $this->roles((string) $this->option('refs'));
        if (is_string($roles)) {
            return $roles;
        }

        return [
            'prompt' => $prompt,
            'roles' => $roles,
            'duration' => (int) $duration,
            'resolution' => $resolution,
            'aspect' => $aspect,
            'delivery' => $delivery,
        ];
    }

    /**
     * @return list<CharacterImageRole>|string
     */
    private function roles(string $option): array|string
    {
        $valid = implode(', ', array_map(fn (CharacterImageRole $role): string => $role->value, CharacterImageRole::cases()));
        $roles = [];

        foreach (array_filter(array_map(trim(...), explode(',', $option)), fn (string $value): bool => $value !== '') as $value) {
            $role = CharacterImageRole::tryFrom(strtolower($value));

            if ($role === null) {
                return "--refs: papel desconhecido «{$value}»; use {$valid}.";
            }

            if (in_array($role, $roles, true)) {
                return "--refs: o papel «{$role->value}» aparece duas vezes.";
            }

            $roles[] = $role;
        }

        if (count($roles) > GeminiVideoClient::MAX_REFERENCE_IMAGES) {
            return sprintf('--refs: no máximo %d imagens de referência.', GeminiVideoClient::MAX_REFERENCE_IMAGES);
        }

        return $roles;
    }

    private function character(): Character|string
    {
        $reference = trim((string) $this->option('character'));

        if ($reference === '') {
            return 'Informe --character=<id ou nome> de um personagem por referências.';
        }

        if (Str::isUuid($reference)) {
            $character = Character::query()->find($reference);
        } else {
            $matches = Character::query()->where('name', $reference)->limit(2)->get();

            if ($matches->count() > 1) {
                return "Há mais de um personagem chamado «{$reference}»: use o id.";
            }

            $character = $matches->first();
        }

        if (! $character instanceof Character) {
            return "Personagem não encontrado: «{$reference}».";
        }

        if ($character->kind !== CharacterKind::Reference) {
            return "O personagem «{$character->name}» não é do tipo referências (decisão 100): o clipe usa as imagens aprovadas.";
        }

        return $character;
    }

    /**
     * The approved image of each role, read from its disk, in the order of the roles.
     *
     * @param  list<CharacterImageRole>  $roles
     * @return list<ReferenceImage>|string
     */
    private function references(Character $character, array $roles): array|string
    {
        $references = [];

        foreach ($roles as $role) {
            $image = $character->approvedImage($role);

            if ($image === null) {
                return "O personagem «{$character->name}» não tem imagem aprovada para «{$role->value}» ({$role->label()}).";
            }

            try {
                /** @var Filesystem $disk */
                $disk = Storage::disk((string) $image->disk);
                $bytes = $disk->get((string) $image->path);
            } catch (Throwable) {
                $bytes = null;
            }

            if (! is_string($bytes) || $bytes === '') {
                return "A imagem aprovada «{$role->value}» do personagem «{$character->name}» não está no disco.";
            }

            if (! hash_equals((string) $image->sha256, hash('sha256', $bytes))) {
                return "A imagem aprovada «{$role->value}» do personagem «{$character->name}» mudou no disco (sha256 diferente).";
            }

            try {
                $references[] = ReferenceImage::fromBytes($bytes, $role->value.($image->label !== null && $image->label !== '' ? " «{$image->label}»" : ''));
            } catch (InvalidArgumentException) {
                return "A imagem aprovada «{$role->value}» do personagem «{$character->name}» não é um PNG, JPEG ou WebP legível.";
            }
        }

        return $references;
    }

    private function finalPrompt(string $prompt, Character $character): string
    {
        $suffix = trim((string) $character->prompt_suffix);

        return $suffix === '' ? $prompt : "{$prompt}\n\n{$suffix}";
    }

    private function showUsage(VideoUsage $usage): void
    {
        $this->info('Campos de usage: '.($usage->rawShape === [] ? '— (resposta sem usage)' : implode(', ', $usage->rawShape)).'.');
        $this->info(sprintf(
            'Tokens: entrada %d, vídeo %d, texto + raciocínio %d (raciocínio %d)%s.',
            $usage->inputTokens,
            $usage->videoOutputTokens,
            $usage->textOutputTokens,
            $usage->thoughtTokens,
            $usage->estimated ? ', estimado' : '',
        ));
    }

    private function showCost(string $label, VideoCost $cost, string $model, VideoUsage $usage): void
    {
        try {
            $parts = $cost->breakdown($model, $usage);
        } catch (MissingPriceException $exception) {
            $this->info("{$label}: indisponível — sem preço vigente ".VideoCost::PROVIDER."/{$exception->sku} em Preços.");

            return;
        } catch (InvalidArgumentException) {
            $this->info("{$label}: indisponível — os preços vigentes ".VideoCost::PROVIDER.'/'.strtolower($model).'-* devem ser por tokens.');

            return;
        }

        $total = $cost->costOf($model, $usage);
        $details = array_map(
            fn (array $part): string => sprintf('%s %d tokens = US$ %s', self::PART_LABELS[$part['part']] ?? $part['part'], $part['tokens'], $part['cost_usd']),
            $parts,
        );

        $this->info(sprintf('%s: US$ %s (%s).', $label, $total, $details === [] ? 'sem tokens' : implode('; ', $details)));
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function json(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
    }

    private function kilobytes(int $bytes): string
    {
        return number_format($bytes / 1024, 1, ',', '.');
    }

    private function seconds(int|float $started): string
    {
        return number_format((hrtime(true) - $started) / 1_000_000_000, 1, ',', '.');
    }

    private function displayTimezone(): string
    {
        $timezone = config('app.display_timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'America/Sao_Paulo';
    }
}
