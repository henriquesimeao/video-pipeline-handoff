<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Audio\ElevenLabs\ElevenLabsClient;
use App\Domain\Audio\ElevenLabs\ElevenLabsException;
use App\Domain\Audio\ElevenLabs\ModelCapabilities;
use App\Domain\Audio\ElevenLabs\ModelInfo;
use App\Domain\Audio\ElevenLabs\Subscription;
use App\Domain\Audio\ElevenLabs\TtsRequest;
use App\Domain\Audio\ElevenLabs\TtsResult;
use App\Domain\Audio\Wav;
use App\Models\ProviderPrice;
use App\Models\Voice;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Model comparison with the real voice (decision 50): generates the first N scenes of a script with each model,
 * using that model's continuity strategy (decision 51), and writes the WAVs plus a report to compare by ear.
 *
 * Output on the `local` disk: `spikes/voice/<YYYYmmdd-His>/<model>/<scene_id>.wav`, `<model>/full.wav`
 * (scenes joined with 300 ms pauses, 700 ms on a section change) and `report.md`. The folder name uses the
 * display timezone. Spends real credits (shown in the subscription); writes no `cost_ledger` rows.
 *
 * `--sample-rate` picks the PCM rate (default 44 100, as in production). 44,1 kHz needs Pro or above, so on a
 * lower plan the command warns before the confirmation and suggests 24 000; the comparison between models is
 * still fair at the same rate (decision 66). On the free plan the report also notes that it allows no
 * commercial use.
 *
 * The subscription is read before the first model and after each one, so the report compares the credits
 * predicted from `credits_per_char` (decision 64) with the real change of `character_count`, and says whether
 * `next_character_count_reset_unix` stayed the same across the readings.
 *
 * @phpstan-type SpikeScene array{scene_id: string, section: ?string, narration: string, delivery: ?string, previous: ?string, next: ?string}
 * @phpstan-type SceneOutcome array{scene_id: string, chars: int, credits: int, duration_ms: int, wall_ms: int, request_id: ?string, alignment: bool, normalized_alignment: bool, alignment_chars: ?int, text_chars: int}
 * @phpstan-type ModelRun array{model: string, capabilities: ModelCapabilities, listed: ?ModelInfo, scenes: list<SceneOutcome>, errors: list<string>, wall_ms: int, full_ms: ?int}
 * @phpstan-type ModelOutcome array{model: string, capabilities: ModelCapabilities, listed: ?ModelInfo, scenes: list<SceneOutcome>, errors: list<string>, wall_ms: int, full_ms: ?int, subscription_before: ?Subscription, subscription_after: ?Subscription, subscription_error: ?string}
 */
final class VoiceSpikeCommand extends Command
{
    private const string DISK = 'local';

    private const int PAUSE_BETWEEN_SCENES_MS = 300;

    private const int PAUSE_SECTION_CHANGE_MS = 700;

    private const string PRICE_PROVIDER = 'elevenlabs';

    private const string PRICE_SKU = 'tts-pro-credit';

    /**
     * Subscription tiers that can generate `pcm_44100` (Pro and above; decision 66). Any other tier, or none,
     * gets a warning before the confirmation when the spike runs at 44 100 Hz.
     *
     * @var list<string>
     */
    private const array PCM_44100_TIERS = ['pro', 'scale', 'business', 'growing_business', 'enterprise'];

    public const string CONFIRMATION = 'Gerar os áudios agora? Isso gasta créditos reais da ElevenLabs.';

    /** @var string */
    protected $signature = 'pipeline:voice-spike
        {voice : UUID of a voice}
        {--models=eleven_v3,eleven_v4,eleven_multilingual_v2 : Comma-separated ElevenLabs model ids}
        {--scenes=3 : Number of scenes from the start of the script}
        {--script=docs/contracts/examples/elevator.v1.json : Script JSON (relative to the project root or absolute)}
        {--sample-rate=44100 : PCM rate: 16000, 22050, 24000 or 44100 (44100 needs the Pro plan; use 24000 on the free plan)}
        {--force : Do not ask for confirmation before spending credits}';

    /** @var string */
    protected $description = 'Compara modelos da ElevenLabs com a voz real (decisão 50); gasta créditos da assinatura';

    public function handle(ElevenLabsClient $client): int
    {
        if (! $client->hasApiKey()) {
            $this->error('ELEVENLABS_API_KEY não está configurada no .env; nada foi enviado à ElevenLabs.');

            return self::FAILURE;
        }

        $voice = $this->voice();
        $models = $this->models();
        $sceneCount = $this->sceneCount();
        $sampleRate = $this->sampleRate();
        $scenes = $voice !== null && $models !== null && $sceneCount !== null && $sampleRate !== null ? $this->scenes($sceneCount) : null;

        if ($voice === null || $models === null || $sampleRate === null || $scenes === null) {
            return self::FAILURE;
        }

        try {
            $listed = $client->models();
            $subscription = $client->subscription();
        } catch (ElevenLabsException $exception) {
            $this->error('Falha ao consultar a ElevenLabs: '.$exception->getMessage());

            return self::FAILURE;
        }

        $listedById = [];
        foreach ($listed as $info) {
            $listedById[$info->modelId] = $info;
        }

        $this->printModels($listed, $models, $listedById);
        $this->printSubscription($subscription);
        $this->warnAboutPlan($subscription, $sampleRate);

        $planned = $this->planned($voice, $models, $scenes);
        $this->printEstimate($planned['chars'], $planned['credits'], $subscription);

        $this->info(sprintf('Serão geradas %d cena(s) com %d modelo(s).', count($scenes), count($models)));

        if (! $this->option('force') && ! $this->confirm(self::CONFIRMATION, false)) {
            $this->info('Cancelado: nenhum áudio foi gerado.');

            return self::SUCCESS;
        }

        $startedAt = CarbonImmutable::now($this->displayTimezone());
        $directory = 'spikes/voice/'.$startedAt->format('Ymd-His');

        $outcomes = [];
        $before = $subscription;
        foreach ($models as $model) {
            $outcome = $this->runModel($client, $voice, $model, $scenes, $directory, $listedById[$model] ?? null, $sampleRate);

            try {
                $after = $client->subscription();
                $outcome['subscription_error'] = null;
            } catch (ElevenLabsException $exception) {
                $after = null;
                $outcome['subscription_error'] = $exception->getMessage();
            }

            $outcome['subscription_before'] = $before;
            $outcome['subscription_after'] = $after;
            $outcomes[] = $outcome;
            $before = $after;

            $this->line(sprintf(
                '%s: %d/%d cena(s), %s s de áudio, %s s%s',
                $model, count($outcome['scenes']), count($scenes),
                $this->seconds(array_sum(array_column($outcome['scenes'], 'duration_ms'))),
                $this->seconds($outcome['wall_ms']),
                $outcome['errors'] === [] ? '' : ' — erro: '.$outcome['errors'][0],
            ));
            $this->line('  '.$this->creditsLine($outcome));
        }

        $disk = Storage::disk(self::DISK);
        $disk->put("{$directory}/report.md", $this->report($voice, $scenes, $subscription, $startedAt, $outcomes, $sampleRate));
        $this->info('Relatório: '.$disk->path("{$directory}/report.md"));
        $this->info('Para copiar os arquivos para o host: docker compose cp app:'.$disk->path($directory).' ./spikes/');

        foreach ($outcomes as $outcome) {
            if ($outcome['errors'] !== []) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<SpikeScene>  $scenes
     * @return ModelRun
     */
    private function runModel(ElevenLabsClient $client, Voice $voice, string $model, array $scenes, string $directory, ?ModelInfo $listed, int $sampleRate): array
    {
        $outcome = [
            'model' => $model,
            'capabilities' => ModelCapabilities::for($model),
            'listed' => $listed,
            'scenes' => [],
            'errors' => [],
            'wall_ms' => 0,
            'full_ms' => null,
        ];

        $disk = Storage::disk(self::DISK);
        $modelStart = hrtime(true);
        $requestIds = [];
        $wavs = [];
        $silences = [];
        $previousSection = null;

        foreach ($scenes as $index => $scene) {
            $sceneStart = hrtime(true);

            try {
                $request = TtsRequest::forScene(
                    $voice, $scene['scene_id'], $scene['narration'], $scene['delivery'],
                    $scene['previous'], $scene['next'], $requestIds, $model,
                );
                $result = $client->synthesize($request, $sampleRate);
                $wav = Wav::fromPcm16Mono($result->pcm, $result->sampleRate);
                $disk->put("{$directory}/{$model}/{$scene['scene_id']}.wav", $wav);
            } catch (Throwable $exception) {
                $outcome['errors'][] = sprintf('cena %s: %s', $scene['scene_id'], $this->describe($exception));
                break;
            }

            if ($result->requestId !== null) {
                $requestIds[] = $result->requestId;
            }

            $wavs[] = $wav;
            $silences[] = match (true) {
                $index === 0 => 0,
                $scene['section'] !== $previousSection => self::PAUSE_SECTION_CHANGE_MS,
                default => self::PAUSE_BETWEEN_SCENES_MS,
            };
            $previousSection = $scene['section'];

            $outcome['scenes'][] = [
                'scene_id' => $scene['scene_id'],
                'chars' => $result->billedCharacters,
                'credits' => $result->billedCredits,
                'duration_ms' => $result->durationMs,
                'wall_ms' => $this->elapsedMs($sceneStart),
                'request_id' => $result->requestId,
                'alignment' => $result->alignment !== null,
                'normalized_alignment' => $result->normalizedAlignment !== null,
                'alignment_chars' => $result->alignment?->characterCount(),
                'text_chars' => $request->characterCount(),
            ];
        }

        if ($wavs !== []) {
            try {
                $full = Wav::concat($wavs, $silences);
                $disk->put("{$directory}/{$model}/full.wav", $full);
                $outcome['full_ms'] = Wav::durationMs($full);
            } catch (Throwable $exception) {
                $outcome['errors'][] = 'full.wav: '.$this->describe($exception);
            }
        }

        $outcome['wall_ms'] = $this->elapsedMs($modelStart);

        return $outcome;
    }

    private function voice(): ?Voice
    {
        $id = (string) $this->argument('voice');
        $voice = Str::isUuid($id) ? Voice::query()->find($id) : null;

        if ($voice === null) {
            $this->error('Voz não encontrada: informe o UUID de uma voz cadastrada (Cadastros → Vozes).');
        }

        return $voice;
    }

    /**
     * @return non-empty-list<string>|null
     */
    private function models(): ?array
    {
        $option = $this->option('models');
        $models = array_values(array_unique(array_filter(
            array_map(trim(...), explode(',', is_string($option) ? $option : '')),
            static fn (string $model): bool => $model !== '',
        )));

        if ($models === []) {
            $this->error('Informe ao menos um modelo em --models.');

            return null;
        }

        foreach ($models as $model) {
            if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*$/', $model) !== 1) {
                $this->error("Modelo inválido em --models: «{$model}».");

                return null;
            }
        }

        return $models;
    }

    private function sceneCount(): ?int
    {
        $option = $this->option('scenes');

        if (! is_string($option) || preg_match('/^[1-9]\d{0,2}$/', $option) !== 1) {
            $this->error('--scenes deve ser um número inteiro de 1 a 999.');

            return null;
        }

        return (int) $option;
    }

    /**
     * `--sample-rate`, one of {@see ElevenLabsClient::SAMPLE_RATES}.
     */
    private function sampleRate(): ?int
    {
        $option = $this->option('sample-rate');
        $rate = is_string($option) && preg_match('/^\d{1,6}$/', $option) === 1 ? (int) $option : null;

        if ($rate === null || ! in_array($rate, ElevenLabsClient::SAMPLE_RATES, true)) {
            $this->error('--sample-rate deve ser um destes valores: '.implode(', ', ElevenLabsClient::SAMPLE_RATES).'.');

            return null;
        }

        return $rate;
    }

    /**
     * 44,1 kHz needs Pro or above (decision 66): warn before the confirmation when the plan is not known to allow it.
     */
    private function warnAboutPlan(Subscription $subscription, int $sampleRate): void
    {
        if ($sampleRate !== TtsResult::SAMPLE_RATE || $this->allowsPcm44100($subscription)) {
            return;
        }

        $this->warn(sprintf(
            'O plano %s não gera PCM 44,1 kHz (exige Pro ou superior): a geração deve falhar. Para comparar os modelos, use --sample-rate=24000.',
            $subscription->tier !== null ? "«{$subscription->tier}»" : 'da conta (desconhecido)',
        ));
    }

    private function allowsPcm44100(Subscription $subscription): bool
    {
        return in_array(strtolower((string) $subscription->tier), self::PCM_44100_TIERS, true);
    }

    private function isFreeTier(Subscription $subscription): bool
    {
        return strtolower((string) $subscription->tier) === 'free';
    }

    private function kilohertz(int $sampleRate): string
    {
        return rtrim(rtrim(number_format($sampleRate / 1000, 2, ',', ''), '0'), ',').' kHz';
    }

    /**
     * First `$count` scenes of the script, with the neighbour narrations (previous/next in the whole script).
     *
     * @return non-empty-list<SpikeScene>|null
     */
    private function scenes(int $count): ?array
    {
        $option = $this->option('script');
        $path = is_string($option) ? $option : '';
        $path = str_starts_with($path, '/') ? $path : base_path($path);

        $json = is_file($path) ? file_get_contents($path) : false;
        $script = $json === false ? null : json_decode($json, true);
        $all = is_array($script) && is_array($script['scenes'] ?? null) && array_is_list($script['scenes']) ? $script['scenes'] : null;

        if ($all === null || $all === []) {
            $this->error("Roteiro sem cenas ou ilegível: {$path}");

            return null;
        }

        if ($count > count($all)) {
            $this->warn(sprintf('O roteiro tem só %d cena(s); serão usadas todas.', count($all)));
        }

        $scenes = [];
        foreach (array_slice($all, 0, $count) as $index => $scene) {
            $sceneId = is_array($scene) ? ($scene['scene_id'] ?? null) : null;
            $narration = is_array($scene) ? ($scene['narration'] ?? null) : null;

            if (! is_string($sceneId) || preg_match('/^[A-Za-z0-9_-]+$/', $sceneId) !== 1 || ! is_string($narration) || trim($narration) === '') {
                $this->error(sprintf('Cena %d do roteiro sem scene_id válido ou sem narração.', $index + 1));

                return null;
            }

            $scenes[] = [
                'scene_id' => $sceneId,
                'section' => is_string($scene['section'] ?? null) ? $scene['section'] : null,
                'narration' => $narration,
                'delivery' => is_string($scene['delivery'] ?? null) ? $scene['delivery'] : null,
                'previous' => $this->narrationAt($all, $index - 1),
                'next' => $this->narrationAt($all, $index + 1),
            ];
        }

        return $scenes;
    }

    /**
     * @param  list<mixed>  $scenes
     */
    private function narrationAt(array $scenes, int $index): ?string
    {
        $scene = $scenes[$index] ?? null;

        return is_array($scene) && is_string($scene['narration'] ?? null) ? $scene['narration'] : null;
    }

    /**
     * Characters and credits every model will be billed for (audio tags included; credits by the model's
     * `credits_per_char`). From a scene over a model's limit on, that model counts 0: it will stop there with
     * `text_too_long` before calling.
     *
     * @param  list<string>  $models
     * @param  list<SpikeScene>  $scenes
     * @return array{chars: int, credits: int}
     */
    private function planned(Voice $voice, array $models, array $scenes): array
    {
        $chars = 0;
        $credits = 0;

        foreach ($models as $model) {
            foreach ($scenes as $scene) {
                try {
                    $request = TtsRequest::forScene(
                        $voice, $scene['scene_id'], $scene['narration'], $scene['delivery'], null, null, [], $model,
                    );
                } catch (ElevenLabsException) {
                    break;
                }

                $chars += $request->characterCount();
                $credits += $request->credits;
            }
        }

        return ['chars' => $chars, 'credits' => $credits];
    }

    /**
     * @param  list<ModelInfo>  $listed
     * @param  list<string>  $requested
     * @param  array<string, ModelInfo>  $listedById
     */
    private function printModels(array $listed, array $requested, array $listedById): void
    {
        $this->info('Modelos da conta (GET /v1/models):');
        $this->table(
            ['model_id', 'TTS', 'máx. caracteres', 'idiomas'],
            array_map(static fn (ModelInfo $info): array => [
                $info->modelId,
                $info->canDoTextToSpeech ? 'sim' : 'não',
                $info->maximumTextLengthPerRequest ?? '—',
                count($info->languages),
            ], $listed),
        );

        $this->info('Modelos pedidos (capacidades em config/pipeline.php):');
        $this->table(
            ['model_id', 'na conta', 'máx. (config)', 'máx. (API)', 'audio tags', 'stitching', 'language_code'],
            array_map(function (string $model) use ($listedById): array {
                $capabilities = ModelCapabilities::for($model);

                return [
                    $model,
                    isset($listedById[$model]) ? 'sim' : 'NÃO',
                    $capabilities->maxChars.($capabilities->known ? '' : ' (padrão)'),
                    $listedById[$model]->maximumTextLengthPerRequest ?? '—',
                    $this->yesNo($capabilities->audioTags),
                    $this->yesNo($capabilities->stitching),
                    $this->yesNo($capabilities->languageCode),
                ];
            }, $requested),
        );

        foreach ($requested as $model) {
            if (! isset($listedById[$model])) {
                $this->warn("O modelo {$model} não aparece em GET /v1/models; a geração com ele deve falhar.");
            }
        }
    }

    private function printSubscription(Subscription $subscription): void
    {
        $this->info(sprintf(
            'Assinatura: %s créditos usados de %s (restam %s); renova em %s; plano %s.',
            number_format($subscription->characterCount, 0, ',', '.'),
            number_format($subscription->characterLimit, 0, ',', '.'),
            number_format($subscription->remaining(), 0, ',', '.'),
            $this->resetsAt($subscription),
            $subscription->tier ?? '—',
        ));
    }

    private function printEstimate(int $chars, int $credits, Subscription $subscription): void
    {
        $price = ProviderPrice::currentFor(self::PRICE_PROVIDER, self::PRICE_SKU);
        $cost = $price !== null ? $this->costUsd($credits, $price) : null;

        $this->info(sprintf(
            'Total a gastar: %s caracteres, %s créditos%s.',
            number_format($chars, 0, ',', '.'),
            number_format($credits, 0, ',', '.'),
            match (true) {
                $price === null => ' — sem preço vigente '.self::PRICE_PROVIDER.'/'.self::PRICE_SKU.' em Preços',
                $cost === null => " — unidade de preço não reconhecida: «{$price->unit_type}»",
                default => " ≈ US$ {$cost} (preço efetivo {$price->unit_price_usd} por {$price->unit_type})",
            },
        ));

        if ($credits > $subscription->remaining()) {
            $this->warn('O total passa dos créditos restantes do ciclo: o excedente é cobrado à parte (decisão 60).');
        }
    }

    /**
     * Cost of `$credits` credits at a per-credit price such as `0.165000` per `1k chars` (decision 64; one credit
     * is priced as one character of the plan; bcmath, 4 decimals, truncated). Null when the unit is not a number
     * of characters or credits.
     */
    private function costUsd(int $credits, ProviderPrice $price): ?string
    {
        if (preg_match('/^(\d+)?\s*([kM])?\s*(?:chars?|characters?|credits?)$/', trim($price->unit_type), $match) !== 1) {
            return null;
        }

        $scale = (int) (($match[1] ?? '') !== '' ? $match[1] : 1) * match ($match[2] ?? '') {
            'k' => 1_000,
            'M' => 1_000_000,
            default => 1,
        };

        if ($scale <= 0) {
            return null;
        }

        return bcdiv(bcmul((string) $credits, (string) $price->unit_price_usd, 6), (string) $scale, 4);
    }

    /**
     * @param  list<SpikeScene>  $scenes
     * @param  list<ModelOutcome>  $outcomes
     */
    private function report(Voice $voice, array $scenes, Subscription $subscription, CarbonImmutable $startedAt, array $outcomes, int $sampleRate): string
    {
        $lines = [
            '# Teste de modelos da ElevenLabs — '.$startedAt->format('d/m/Y H:i:s').' ('.$startedAt->getTimezone()->getName().')',
            '',
            sprintf('- Voz: %s (`%s`), idioma %s, modelo cadastrado `%s`', $voice->name, $voice->provider_voice_id, $voice->language, $voice->model_id),
            sprintf('- Roteiro: `%s`; cenas: %s', $this->option('script'), implode(', ', array_column($scenes, 'scene_id'))),
            sprintf('- Formato: `%s` (WAV 16 bits mono %s); `full.wav` com %d ms entre cenas e %d ms na troca de seção',
                ElevenLabsClient::outputFormat($sampleRate), $this->kilohertz($sampleRate), self::PAUSE_BETWEEN_SCENES_MS, self::PAUSE_SECTION_CHANGE_MS),
            sprintf('- Assinatura antes do teste: %d de %d créditos usados; renova em %s; plano %s',
                $subscription->characterCount, $subscription->characterLimit, $this->resetsAt($subscription), $subscription->tier ?? '—'),
            '- '.$this->resetSummary($subscription, $outcomes),
        ];

        if ($this->isFreeTier($subscription)) {
            $lines[] = '- Plano free: não permite uso comercial; a produção exige um plano pago (Pro ou superior, decisão 66).';
        }

        $lines[] = '';

        foreach ($outcomes as $outcome) {
            $capabilities = $outcome['capabilities'];
            $sceneRows = $outcome['scenes'];

            $lines[] = "## {$outcome['model']}";
            $lines[] = '';
            $lines[] = sprintf(
                'Config: máx. %d caracteres%s, audio tags %s, stitching %s, language_code %s, %s crédito(s) por caractere. GET /v1/models: %s.',
                $capabilities->maxChars,
                $capabilities->known ? '' : ' (padrão: modelo fora do config)',
                $this->yesNo($capabilities->audioTags),
                $this->yesNo($capabilities->stitching),
                $this->yesNo($capabilities->languageCode),
                $this->decimal($capabilities->creditsPerChar),
                $outcome['listed'] === null
                    ? 'modelo ausente'
                    : 'máx. '.($outcome['listed']->maximumTextLengthPerRequest ?? '—').' caracteres, TTS '.$this->yesNo($outcome['listed']->canDoTextToSpeech),
            );
            $lines[] = '';

            if ($sceneRows !== []) {
                $lines[] = '| Cena | Caracteres | Créditos previstos | Áudio (s) | Tempo (s) | request-id | Alinhamento | Alinh. normalizado | Caracteres do alinhamento = texto? |';
                $lines[] = '|---|---|---|---|---|---|---|---|---|';

                foreach ($sceneRows as $row) {
                    $lines[] = sprintf(
                        '| %s | %d | %d | %s | %s | %s | %s | %s | %s |',
                        $row['scene_id'],
                        $row['chars'],
                        $row['credits'],
                        $this->seconds($row['duration_ms']),
                        $this->seconds($row['wall_ms']),
                        $row['request_id'] !== null ? '`'.str_replace(['|', '`'], '', $row['request_id']).'`' : '—',
                        $this->yesNo($row['alignment']),
                        $this->yesNo($row['normalized_alignment']),
                        match (true) {
                            $row['alignment_chars'] === null => '—',
                            $row['alignment_chars'] === $row['text_chars'] => "sim ({$row['text_chars']})",
                            default => "não ({$row['alignment_chars']} ≠ {$row['text_chars']})",
                        },
                    );
                }

                $lines[] = '';
            }

            $lines[] = sprintf(
                'Total: %d caracteres, %s s de áudio, %s s de tempo de parede%s.',
                array_sum(array_column($sceneRows, 'chars')),
                $this->seconds(array_sum(array_column($sceneRows, 'duration_ms'))),
                $this->seconds($outcome['wall_ms']),
                $outcome['full_ms'] !== null ? '; `full.wav` com '.$this->seconds($outcome['full_ms']).' s' : '',
            );
            $lines[] = '';
            $lines[] = $this->creditsLine($outcome);
            $lines[] = '';
            $lines[] = $outcome['errors'] === [] ? 'Erros: nenhum.' : 'Erros:';

            foreach ($outcome['errors'] as $error) {
                $lines[] = '- '.str_replace(["\r", "\n"], ' ', $error);
            }

            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * Credits predicted for the scenes generated vs the real change of the subscription's `character_count`.
     *
     * @param  ModelOutcome  $outcome
     */
    private function creditsLine(array $outcome): string
    {
        $predicted = array_sum(array_column($outcome['scenes'], 'credits'));
        $before = $outcome['subscription_before'];
        $after = $outcome['subscription_after'];
        $prefix = 'Créditos: previstos '.$predicted;

        if ($after === null) {
            return $prefix.'; consumo real indisponível (falha ao ler a assinatura depois do modelo: '
                .str_replace(["\r", "\n"], ' ', (string) $outcome['subscription_error']).').';
        }

        if ($before === null) {
            return $prefix.'; consumo real indisponível (a assinatura antes do modelo não pôde ser lida).';
        }

        if (! $this->sameReset($before, $after)) {
            return sprintf('%s; consumo real não comparável: o ciclo renovou durante o teste (renovação de %s para %s).',
                $prefix, $this->resetsAt($before), $this->resetsAt($after));
        }

        $real = $after->characterCount - $before->characterCount;

        return sprintf('%s, consumo real %d (de %d para %d) — %s.',
            $prefix, $real, $before->characterCount, $after->characterCount,
            $real === $predicted ? 'confere' : 'diferença de '.($real - $predicted));
    }

    /**
     * Whether `next_character_count_reset_unix` stayed the same in every subscription reading.
     *
     * @param  list<ModelOutcome>  $outcomes
     */
    private function resetSummary(Subscription $first, array $outcomes): string
    {
        $readings = [$first];
        foreach ($outcomes as $outcome) {
            if ($outcome['subscription_after'] !== null) {
                $readings[] = $outcome['subscription_after'];
            }
        }

        $distinct = [];
        foreach ($readings as $reading) {
            $distinct[$reading->resetsAt?->getTimestamp() ?? 'null'] = $this->resetsAt($reading);
        }

        return count($distinct) === 1
            ? sprintf('Renovação do ciclo (`next_character_count_reset_unix`) igual nas %d leituras da assinatura: sim (%s)',
                count($readings), $this->resetsAt($first))
            : sprintf('Renovação do ciclo (`next_character_count_reset_unix`) igual nas %d leituras da assinatura: não (%s)',
                count($readings), implode('; ', $distinct));
    }

    private function sameReset(Subscription $a, Subscription $b): bool
    {
        return $a->resetsAt?->getTimestamp() === $b->resetsAt?->getTimestamp();
    }

    private function decimal(float $value): string
    {
        return rtrim(rtrim(number_format($value, 6, ',', ''), '0'), ',');
    }

    /**
     * Safe one-line description of a failure (ElevenLabs messages never carry the key or the text).
     */
    private function describe(Throwable $exception): string
    {
        $message = $exception instanceof ElevenLabsException
            ? $exception->getMessage()
            : class_basename($exception).': '.mb_strimwidth($exception->getMessage(), 0, 300, '…');

        return $exception instanceof ElevenLabsException && $exception->isRetryable()
            ? $message.' (temporário)'
            : $message;
    }

    private function resetsAt(Subscription $subscription): string
    {
        if ($subscription->resetsAt === null) {
            return '—';
        }

        return $subscription->resetsAt->setTimezone($this->displayTimezone())->format('d/m/Y H:i').' ('.$this->displayTimezone().')';
    }

    private function displayTimezone(): string
    {
        $timezone = config('app.display_timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'America/Sao_Paulo';
    }

    private function elapsedMs(int|float $start): int
    {
        return (int) round((hrtime(true) - $start) / 1_000_000);
    }

    private function seconds(int|float $milliseconds): string
    {
        return number_format($milliseconds / 1000, 2, ',', '.');
    }

    private function yesNo(bool $value): string
    {
        return $value ? 'sim' : 'não';
    }
}
