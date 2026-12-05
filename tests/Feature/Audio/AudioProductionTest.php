<?php

declare(strict_types=1);

use App\Domain\Audio\AudioProduction;
use App\Domain\Audio\ElevenLabs\ElevenLabsAccount;
use App\Domain\Audio\NarrationAssembler;
use App\Domain\Audio\PauseReason;
use App\Domain\Audio\ProductionBlocked;
use App\Domain\Audio\SceneAudioFiles;
use App\Domain\Audio\SceneAudioGenerator;
use App\Domain\Audio\Wav;
use App\Domain\Costs\CostMath;
use App\Domain\Costs\UsdFormat;
use App\Domain\Costs\VideoBudget;
use App\Domain\Production\VideoProduction;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoKind;
use App\Enums\VideoStatus;
use App\Events\VideoAudioCompleted;
use App\Jobs\Audio\GenerateSceneAudio;
use App\Models\Asset;
use App\Models\BudgetApproval;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\ProviderPrice;
use App\Models\ProviderQuotaApproval;
use App\Models\User;
use App\Models\Video;
use Carbon\CarbonImmutable;
use Illuminate\Bus\PendingBatch;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AudioFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    Event::fake([VideoAudioCompleted::class]);
    config()->set('services.elevenlabs.key', 'sk_test_audio');
    AudioFakes::price();
    // A Pro account by default («Produzir» reads the plan); tests call fakeApi() again to change the answers.
    AudioFakes::fakeApi();
});

function production(): AudioProduction
{
    return app(AudioProduction::class);
}

function videoGates(): VideoProduction
{
    return app(VideoProduction::class);
}

/**
 * @return list<PipelineStep>
 */
function audioStepsOf(Video $video): array
{
    $order = array_flip(AudioFakes::EXAMPLE_SCENES);

    return PipelineStep::query()
        ->where('video_id', $video->getKey())
        ->where('step', PipelineStepName::Audio)
        ->get()
        ->sortBy(fn (PipelineStep $step): int => $order[$step->scene_key])
        ->values()
        ->all();
}

function stepOf(Video $video, string $sceneKey): PipelineStep
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('scene_key', $sceneKey)->firstOrFail();
}

/**
 * Narrations of the contract example, by scene id.
 *
 * @return array<string, string>
 */
function exampleNarrations(): array
{
    $script = json_decode((string) file_get_contents(base_path('docs/contracts/examples/elevator.v1.json')), true);

    return array_column($script['scenes'], 'narration', 'scene_id');
}

describe('«Produzir»', function (): void {
    it('creates the video, one audio step per scene with its estimate and a captions step', function (): void {
        Bus::fake();
        $revision = AudioFakes::revision();

        $video = production()->start($revision);

        $narrations = exampleNarrations();
        $steps = audioStepsOf($video);

        expect($video->status)->toBe(VideoStatus::Producing)
            ->and($video->kind)->toBe(VideoKind::Long)
            ->and($video->renderer->value)->toBe('hyperframes')
            ->and(array_map(fn (PipelineStep $step): ?string => $step->scene_key, $steps))->toBe(AudioFakes::EXAMPLE_SCENES)
            ->and(array_map(fn (PipelineStep $step): PipelineStepStatus => $step->status, $steps))->each->toBe(PipelineStepStatus::Pending)
            // multilingual v2: 1 credit per character, no tags; 0.165 per 1k credits.
            ->and($steps[0]->estimated_cost_usd)->toBe(CostMath::cost((string) mb_strlen($narrations['s001']), '0.165', 1000))
            ->and(PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Captions)->sole()->estimated_cost_usd)->toBeNull();
    });

    it('takes the renderer override of the payload', function (): void {
        Bus::fake();
        $revision = AudioFakes::revision();
        $payload = $revision->payload;
        $payload['renderer'] = 'remotion';
        $revision = $revision->replicate()->fill(['revision' => 2, 'payload' => $payload, 'checksum' => str_repeat('a', 64)]);
        $revision->save();

        expect(production()->start($revision)->renderer->value)->toBe('remotion');
    });

    it('runs the scenes in parallel (batch) with a model without stitching', function (): void {
        Bus::fake();
        $video = production()->start(AudioFakes::revision('eleven_v3'));

        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->count() === 6
            && $batch->queue() === 'audio'
            && $batch->allowsFailures()
            && $batch->jobs->pluck('stepId')->all() === array_map(fn (PipelineStep $step): string => $step->getKey(), audioStepsOf($video)));
        Bus::assertNotDispatched(GenerateSceneAudio::class);
    });

    it('runs the scenes in order (chain) with a stitching model', function (): void {
        Bus::fake();
        $video = production()->start(AudioFakes::revision('eleven_multilingual_v2'));
        $ids = array_map(fn (PipelineStep $step): string => $step->getKey(), audioStepsOf($video));

        Bus::assertChained(array_fill(0, 6, GenerateSceneAudio::class));
        Bus::assertDispatched(GenerateSceneAudio::class, function (GenerateSceneAudio $job) use ($ids): bool {
            $chained = array_map(fn (string $serialized): string => unserialize($serialized)->stepId, $job->chained);

            return $job->stepId === $ids[0] && $job->queue === 'audio' && $chained === array_slice($ids, 1);
        });
        Bus::assertNothingBatched();
    });

    it('refuses to start while a blocker exists', function (): void {
        $revision = AudioFakes::revision();
        config()->set('services.elevenlabs.key', '');

        production()->start($revision);
    })->throws(ProductionBlocked::class, 'ELEVENLABS_API_KEY não está configurada no .env.');
});

describe('generation', function (): void {
    it('produces every scene: files, assets, ledger in credits, narration and the event once', function (): void {
        AudioFakes::fakeApi();
        $revision = AudioFakes::revision();

        $video = production()->start($revision)->refresh();

        $disk = Storage::disk('local');
        $steps = audioStepsOf($video);
        $narrations = exampleNarrations();

        expect(array_map(fn (PipelineStep $step): PipelineStepStatus => $step->status, $steps))->each->toBe(PipelineStepStatus::Done)
            ->and($steps[0]->attempts)->toBe(1)
            ->and($video->status)->toBe(VideoStatus::Producing)
            ->and($video->duration_ms)->toBe(6 * AudioFakes::SCENE_MS + array_sum(AudioFakes::EXAMPLE_PAUSES))
            ->and(AudioFakes::ttsRequests())->toHaveCount(6);

        $audio = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Audio)->where('scene_key', 's002')->sole();
        $alignment = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Alignment)->where('scene_key', 's002')->sole();

        expect($audio->path)->toMatch('#^audio/'.$audio->input_hash.'/[0-9a-z]{26}\.wav$#')
            ->and($alignment->path)->toBe(substr($audio->path, 0, -4).'.alignment.json')
            ->and($audio->pipeline_step_id)->toBe($steps[1]->getKey())
            ->and($audio->checksum)->toBe(hash('sha256', (string) $disk->get($audio->path)))
            ->and($audio->meta)->toBeJsonEquivalentTo([
                'duration_ms' => 500,
                'sample_rate' => 44_100,
                'request_id' => 'req-2',
                'billed_characters' => mb_strlen($narrations['s002']),
                'billed_credits' => mb_strlen($narrations['s002']),
                'model_id' => 'eleven_multilingual_v2',
                'reused_from_asset_id' => null,
                'cost_ledger_id' => CostLedger::query()->where('pipeline_step_id', $steps[1]->getKey())->sole()->getKey(),
            ])
            ->and($alignment->meta)->toBe(['has_alignment' => true])
            ->and(Wav::durationMs((string) $disk->get($audio->path)))->toBe(500);

        $file = json_decode((string) $disk->get($alignment->path), true);
        expect(array_keys($file))->toBe(['version', 'scene_id', 'section', 'narration', 'text_sent', 'tag_prefix_length', 'duration_ms', 'request_id', 'alignment', 'normalized_alignment'])
            ->and($file['version'])->toBe(1)
            ->and($file['scene_id'])->toBe('s002')
            ->and($file['section'])->toBe('The safety brake')
            ->and($file['text_sent'])->toBe($narrations['s002'])
            ->and($file['tag_prefix_length'])->toBe(0)
            ->and($file['request_id'])->toBe('req-2')
            ->and($file['alignment']['characters'])->toBe(mb_str_split($narrations['s002']))
            ->and($file['normalized_alignment'])->toBeNull();

        $ledger = CostLedger::query()->where('video_id', $video->getKey())->get();
        expect($ledger)->toHaveCount(6)
            ->and($ledger->pluck('unit_type')->unique()->all())->toBe(['credits'])
            ->and($ledger->pluck('operation')->unique()->all())->toBe(['tts'])
            ->and(CostLedger::query()->where('pipeline_step_id', $steps[1]->getKey())->sole()->units)->toBe(mb_strlen($narrations['s002']).'.0000');

        $narration = app(NarrationAssembler::class)->narration($video);
        expect($narration?->path)->toBe("videos/{$video->getKey()}/narration.wav")
            ->and($narration?->scene_key)->toBeNull()
            ->and($narration?->meta['duration_ms'])->toBe(5_700)
            ->and(Wav::durationMs((string) $disk->get("videos/{$video->getKey()}/narration.wav")))->toBe(5_700);

        Event::assertDispatchedTimes(VideoAudioCompleted::class, 1);
        Event::assertDispatched(VideoAudioCompleted::class, fn (VideoAudioCompleted $event): bool => $event->video->is($video));
    });

    it('sends neighbours, tags and continuity like the client expects (eleven_v3: tags, no stitching)', function (): void {
        AudioFakes::fakeApi();
        $video = production()->start(AudioFakes::revision('eleven_v3'));
        $narrations = exampleNarrations();

        $first = collect(AudioFakes::ttsRequests())->first(fn (Request $request): bool => str_ends_with((string) $request['text'], $narrations['s001']));

        expect($first['text'])->toBe('[curious, slightly playful] '.$narrations['s001'])
            ->and($first['next_text'])->toBe($narrations['s002'])
            ->and($first->data())->not->toHaveKey('previous_request_ids');

        $file = json_decode((string) Storage::disk('local')->get(
            Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Alignment)->where('scene_key', 's001')->sole()->path,
        ), true);
        expect($file['tag_prefix_length'])->toBe(mb_strlen('[curious, slightly playful] '))
            ->and($file['narration'])->toBe($narrations['s001']);
    });

    it('reuses audio with the same input hash: no call, no cost, same files', function (): void {
        AudioFakes::fakeApi();
        $revision = AudioFakes::revision();
        $first = production()->start($revision);

        expect(production()->plan($revision, withSubscription: false)->reusedScenes)->toBe(6);

        $second = production()->start($revision);

        $paths = fn (Video $video): array => Asset::query()->where('video_id', $video->getKey())->whereNotNull('scene_key')
            ->orderBy('scene_key')->orderBy('type')->pluck('path')->all();

        $reused = Asset::query()->where('video_id', $second->getKey())->where('type', AssetType::Audio)->where('scene_key', 's001')->sole();
        $original = Asset::query()->where('video_id', $first->getKey())->where('type', AssetType::Audio)->where('scene_key', 's001')->sole();

        expect(AudioFakes::ttsRequests())->toHaveCount(6)
            ->and($paths($second))->toBe($paths($first))
            ->and($reused->meta['reused_from_asset_id'])->toBe($original->getKey())
            ->and(CostLedger::query()->where('video_id', $second->getKey())->count())->toBe(0)
            ->and(collect(audioStepsOf($second))->pluck('estimated_cost_usd')->unique()->all())->toBe(['0.0000'])
            ->and(collect(audioStepsOf($second))->pluck('status')->unique()->all())->toBe([PipelineStepStatus::Done])
            ->and($second->refresh()->duration_ms)->toBe(5_700);
    });

    it('does not reuse when the file is gone from disk', function (): void {
        AudioFakes::fakeApi();
        $revision = AudioFakes::revision();
        $first = production()->start($revision);
        $audio = Asset::query()->where('video_id', $first->getKey())->where('type', AssetType::Audio)->where('scene_key', 's003')->sole();
        Storage::disk('local')->delete($audio->path);

        production()->start($revision);

        expect(AudioFakes::ttsRequests())->toHaveCount(7);
    });

    it('sends only the request ids of the previous scenes generated less than 2 hours ago', function (): void {
        Bus::fake();
        AudioFakes::fakeApi();
        $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00:00', 'UTC'));
        $video = production()->start(AudioFakes::revision('eleven_multilingual_v2'));

        $make = function (string $sceneKey, string $requestId, string $createdAt) use ($video): void {
            Asset::factory()->create([
                'video_id' => $video->getKey(), 'type' => AssetType::Audio, 'scene_key' => $sceneKey,
                'meta' => ['duration_ms' => 500, 'request_id' => $requestId, 'reused_from_asset_id' => null],
                'created_at' => $createdAt,
            ]);
        };
        $make('s001', 'req-old', '2026-12-05 09:30:00');   // 2 h 30 min ago
        $make('s002', 'req-fresh-a', '2026-12-05 10:30:00');
        $make('s003', 'req-fresh-b', '2026-12-05 11:30:00');

        (new GenerateSceneAudio(stepOf($video, 's004')->getKey()))->handle(app(SceneAudioGenerator::class));

        expect(AudioFakes::ttsRequests())->toHaveCount(1)
            ->and(AudioFakes::ttsRequests()[0]['previous_request_ids'])->toBe(['req-fresh-a', 'req-fresh-b']);
    });
});

describe('budget gate (decision 59)', function (): void {
    it('pauses every scene over budget, then a new limit resumes them', function (): void {
        AudioFakes::fakeApi();
        $revision = AudioFakes::revision(channel: ['budget_long_usd' => '0.05']);

        $video = production()->start($revision)->refresh();

        expect($video->status)->toBe(VideoStatus::PausedBudget)
            ->and(collect(audioStepsOf($video))->pluck('status')->unique()->all())->toBe([PipelineStepStatus::Paused])
            ->and(PauseReason::of(audioStepsOf($video)[0]->error))->toBe(PauseReason::Budget)
            ->and(audioStepsOf($video)[0]->error)->toContain('passa do limite (US$ 0,05, orçamento do canal)')
            ->and(videoGates()->isPausedFor($video, PauseReason::Budget))->toBeTrue()
            ->and(AudioFakes::ttsRequests())->toBe([]);

        $limit = videoGates()->suggestedLimit($video);
        $approval = videoGates()->approveBudget($video, $limit, User::factory()->create(), 'ok');

        expect($approval)->toBeInstanceOf(BudgetApproval::class)
            ->and($approval->pipeline_step_id)->toBe(audioStepsOf($video)[0]->getKey())
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing)
            ->and(collect(audioStepsOf($video))->pluck('status')->unique()->all())->toBe([PipelineStepStatus::Done])
            ->and(CostLedger::query()->where('video_id', $video->getKey())->count())->toBe(6);
        Event::assertDispatchedTimes(VideoAudioCompleted::class, 1);
    });

    it('suggests the projected total rounded up to the cent and refuses less', function (): void {
        Bus::fake();
        $video = production()->start(AudioFakes::revision());
        stepOf($video, 's001')->forceFill(['status' => PipelineStepStatus::Paused, 'error' => PauseReason::Budget->prefix().' teste'])->save();
        $projected = app(VideoBudget::class)->check($video, '0')->projectedTotalUsd;

        expect(videoGates()->suggestedLimit($video))->toBe(UsdFormat::ceilToCent($projected))
            ->and(bccomp(videoGates()->suggestedLimit($video), $projected, 4))->toBeGreaterThanOrEqual(0);

        videoGates()->approveBudget($video, '0.01', User::factory()->create());
    })->throws(InvalidArgumentException::class, 'below the projected total');
});

describe('quota gate (decision 60)', function (): void {
    it('pauses when the account credits do not cover the scene, then extra credits resume it', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 599_950)));

        $video = production()->start(AudioFakes::revision())->refresh();

        expect($video->status)->toBe(VideoStatus::PausedBudget)
            ->and(collect(audioStepsOf($video))->pluck('status')->unique()->all())->toBe([PipelineStepStatus::Paused])
            ->and(PauseReason::of(audioStepsOf($video)[0]->error))->toBe(PauseReason::Quota)
            ->and(videoGates()->isPausedFor($video, PauseReason::Budget))->toBeFalse()
            ->and(AudioFakes::ttsRequests())->toBe([]);

        $need = videoGates()->quotaNeed($video);
        $totalCredits = array_sum(array_map('mb_strlen', exampleNarrations()));
        expect($need->credits)->toBe($totalCredits)
            ->and($need->shortfall())->toBe(599_950 + $totalCredits - 600_000);

        $approval = videoGates()->approveQuota($video, $need->shortfall(), User::factory()->create());

        expect($approval)->toBeInstanceOf(ProviderQuotaApproval::class)
            ->and($approval->cycle_resets_at->getTimestamp())->toBe(AudioFakes::RESET_UNIX)
            ->and(collect(audioStepsOf($video))->pluck('status')->unique()->all())->toBe([PipelineStepStatus::Done])
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing);
    });

    it('refuses fewer extra credits than the shortfall', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 599_950)));
        $video = production()->start(AudioFakes::revision());

        videoGates()->approveQuota($video, 1, User::factory()->create());
    })->throws(InvalidArgumentException::class, 'Libere ao menos');

    it('asks to check the plan when the cycle reset is unknown', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 599_950, resetUnix: null)));
        $video = production()->start(AudioFakes::revision());

        expect(audioStepsOf($video)[0]->error)->toContain('não informou a renovação do ciclo')
            ->and(videoGates()->quotaNeed($video)->quota)->toBeNull();

        videoGates()->approveQuota($video, 10_000, User::factory()->create());
    })->throws(InvalidArgumentException::class, 'não é possível liberar créditos extras');

    it('counts the credits of other scenes being generated now', function (): void {
        Bus::fake();
        $credits = array_map('mb_strlen', exampleNarrations());
        // s006 alone fits (1 credit to spare); with s001 of another video in flight it does not.
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 600_000 - $credits['s006'] - 1)));
        $video = production()->start(AudioFakes::revision());
        $busy = production()->start(AudioFakes::revision());
        stepOf($busy, 's001')->forceFill(['status' => PipelineStepStatus::Running, 'started_at' => now()])->save();

        (new GenerateSceneAudio(stepOf($video, 's006')->getKey()))->handle(app(SceneAudioGenerator::class));

        expect(stepOf($video, 's006')->status)->toBe(PipelineStepStatus::Paused)
            ->and(stepOf($video, 's006')->error)->toContain('em geração agora '.$credits['s001']);

        // A running step older than the job timeout is a crashed attempt and no longer counts.
        stepOf($busy, 's001')->forceFill(['started_at' => now()->subMinutes(5)])->save();
        stepOf($video, 's006')->forceFill(['status' => PipelineStepStatus::Pending, 'error' => null])->save();
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 600_000 - $credits['s006'] - 1)));
        Cache::forget(ElevenLabsAccount::CACHE_KEY);

        (new GenerateSceneAudio(stepOf($video, 's006')->getKey()))->handle(app(SceneAudioGenerator::class));

        expect(stepOf($video, 's006')->status)->toBe(PipelineStepStatus::Done);
    });
});

describe('retries', function (): void {
    it('releases on 429 respecting Retry-After, then records the cost once on success', function (): void {
        Bus::fake();
        $video = production()->start(AudioFakes::revision());
        $step = stepOf($video, 's001');
        AudioFakes::fakeApi(fn (Request $request, int $number): mixed => $number === 1
            ? Http::response(['detail' => ['code' => 'rate_limit_exceeded', 'message' => 'Too many']], 429, ['Retry-After' => '7'])
            : AudioFakes::ttsSuccess($request, 'req-ok'));

        $first = (new GenerateSceneAudio($step->getKey()))->withFakeQueueInteractions();
        $first->handle(app(SceneAudioGenerator::class));

        $first->assertReleased(delay: 7);
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Pending)
            ->and($step->error)->toContain('Tentativa 1 falhou; nova tentativa em 7 s')
            ->and($step->attempts)->toBe(1);

        $second = (new GenerateSceneAudio($step->getKey()))->withFakeQueueInteractions();
        $second->job->attempts = 2;
        $second->handle(app(SceneAudioGenerator::class));

        $second->assertNotReleased();
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($step->attempts)->toBe(2)
            ->and($step->error)->toBeNull()
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(1);
    });

    it('uses the backoff when a retryable error has no Retry-After', function (int $attempt, int $delay): void {
        Bus::fake();
        $step = stepOf(production()->start(AudioFakes::revision()), 's001');
        AudioFakes::fakeApi(fn (): mixed => Http::response(['detail' => 'boom'], 503));

        $job = (new GenerateSceneAudio($step->getKey()))->withFakeQueueInteractions();
        $job->job->attempts = $attempt;
        $job->handle(app(SceneAudioGenerator::class));

        $job->assertReleased(delay: $delay);
    })->with([[1, 10], [2, 30], [3, 60], [4, 120]]);

    it('fails the step after the last attempt, without a cost', function (): void {
        Bus::fake();
        $video = production()->start(AudioFakes::revision());
        $step = stepOf($video, 's001');
        AudioFakes::fakeApi(fn (): mixed => Http::response(['detail' => 'boom'], 500));

        $job = (new GenerateSceneAudio($step->getKey()))->withFakeQueueInteractions();
        $job->job->attempts = 5;
        $job->handle(app(SceneAudioGenerator::class));

        $job->assertNotReleased();
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toStartWith('A ElevenLabs falhou ou não respondeu em 5 tentativa(s). Detalhe: ElevenLabs HTTP 500')
            ->and(CostLedger::query()->count())->toBe(0)
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing);
    });

    it('fails a non-retryable 422 at once, in pt_BR, without the key', function (): void {
        Bus::fake();
        $video = production()->start(AudioFakes::revision());
        $step = stepOf($video, 's002');
        AudioFakes::fakeApi(fn (): mixed => Http::response(['detail' => ['code' => 'invalid_voice_settings', 'message' => 'bad settings']], 422));

        $job = (new GenerateSceneAudio($step->getKey()))->withFakeQueueInteractions();
        $job->handle(app(SceneAudioGenerator::class));

        $job->assertNotReleased();
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toBe('A ElevenLabs recusou o pedido desta cena. Detalhe: ElevenLabs HTTP 422 (invalid_voice_settings): bad settings')
            ->and($step->error)->not->toContain('sk_test_audio')
            ->and($step->finished_at)->not->toBeNull()
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing)
            ->and(AudioFakes::ttsRequests())->toHaveCount(1);
    });

    it('keeps the files of a paid call when the cost cannot be recorded, and records it on «Tentar de novo»', function (): void {
        $bus = Bus::fake();
        $video = production()->start(AudioFakes::revision());
        $step = stepOf($video, 's001');
        // The price is removed while the (paid) call is in flight, so recording the cost fails afterwards.
        AudioFakes::fakeApi(function (Request $request, int $number): mixed {
            ProviderPrice::query()->each(fn (ProviderPrice $price): ?bool => $price->delete());

            return AudioFakes::ttsSuccess($request, "req-{$number}");
        });

        (new GenerateSceneAudio($step->getKey()))->handle(app(SceneAudioGenerator::class));

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toStartWith('O áudio foi gerado e guardado, mas o custo não foi registrado. Sem preço vigente elevenlabs/tts-credit')
            ->and(Asset::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(2)
            ->and(CostLedger::query()->count())->toBe(0);

        AudioFakes::price();
        Bus::swap($bus->dispatcher);
        production()->retry($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(AudioFakes::ttsRequests())->toHaveCount(1)
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(1);
    });

    it('fails the step on an unexpected error without retrying, and ends normally so a chain goes on', function (): void {
        Bus::fake();
        $step = stepOf(production()->start(AudioFakes::revision()), 's001');
        AudioFakes::fakeApi(fn (): mixed => throw new RuntimeException('disk exploded'));

        $job = (new GenerateSceneAudio($step->getKey()))->withFakeQueueInteractions();
        $job->handle(app(SceneAudioGenerator::class));

        $job->assertNotFailed()->assertNotReleased();
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toContain('Erro inesperado');
    });
});

describe('completion', function (): void {
    it('runs once when the last jobs finish together, and only when every audio step is done', function (): void {
        AudioFakes::fakeApi();
        Bus::fake();
        $video = production()->start(AudioFakes::revision());
        $generator = app(SceneAudioGenerator::class);
        $assembler = app(NarrationAssembler::class);

        foreach (array_slice(AudioFakes::EXAMPLE_SCENES, 0, 5) as $sceneKey) {
            (new GenerateSceneAudio(stepOf($video, $sceneKey)->getKey()))->handle($generator);
        }
        expect($assembler->completeIfReady($video))->toBeFalse();

        (new GenerateSceneAudio(stepOf($video, 's006')->getKey()))->handle($generator);
        // The other "last" job arrives after the first one built the narration.
        expect($assembler->completeIfReady($video))->toBeFalse()
            ->and($assembler->completeIfReady($video))->toBeFalse()
            ->and($video->refresh()->duration_ms)->toBe(5_700)
            ->and(Asset::query()->where('video_id', $video->getKey())->whereNull('scene_key')->count())->toBe(1);
        Event::assertDispatchedTimes(VideoAudioCompleted::class, 1);
    });

    it('applies the channel pauses (decision 55)', function (): void {
        AudioFakes::fakeApi();
        $video = production()->start(AudioFakes::revision(channel: [
            'style' => ['audio' => ['pause_between_scenes_ms' => 100, 'pause_section_change_ms' => 1000]],
        ]));

        // 6 × 500 + 3 section changes × 1000 + 2 × 100.
        expect($video->refresh()->duration_ms)->toBe(6_200)
            ->and(Wav::durationMs((string) Storage::disk('local')->get(SceneAudioFiles::narrationPath($video->getKey()))))->toBe(6_200);
    });
});

describe('«Refazer áudio»', function (): void {
    it('generates the scene again, replaces its assets and runs completion again', function (): void {
        AudioFakes::fakeApi();
        $video = production()->start(AudioFakes::revision());
        $step = stepOf($video, 's002');
        $old = Asset::query()->where('pipeline_step_id', $step->getKey())->get();
        $oldNarration = app(NarrationAssembler::class)->narration($video);

        production()->redo($step);

        $new = Asset::query()->where('video_id', $video->getKey())->where('scene_key', 's002')->get();
        $disk = Storage::disk('local');

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(AudioFakes::ttsRequests())->toHaveCount(7)
            ->and($new)->toHaveCount(2)
            ->and($new->pluck('id')->intersect($old->pluck('id'))->all())->toBe([])
            ->and($new->firstWhere('type', AssetType::Audio)?->meta['request_id'])->toBe('req-7')
            ->and($disk->exists($old->firstWhere('type', AssetType::Audio)->path))->toBeFalse()
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(2)
            ->and(app(NarrationAssembler::class)->narration($video)?->getKey())->not->toBe($oldNarration?->getKey());
        Event::assertDispatchedTimes(VideoAudioCompleted::class, 2);
    });

    it('keeps the old file while another video still uses it', function (): void {
        AudioFakes::fakeApi();
        $revision = AudioFakes::revision();
        $first = production()->start($revision);
        $second = production()->start($revision);
        $shared = Asset::query()->where('video_id', $first->getKey())->where('type', AssetType::Audio)->where('scene_key', 's003')->sole()->path;

        production()->redo(stepOf($second, 's003'));

        expect(Storage::disk('local')->exists($shared))->toBeTrue()
            ->and(Asset::query()->where('video_id', $second->getKey())->where('type', AssetType::Audio)->where('scene_key', 's003')->sole()->path)
            ->not->toBe($shared);
    });

    it('only redoes finished scene steps', function (): void {
        Bus::fake();
        production()->redo(stepOf(production()->start(AudioFakes::revision()), 's001'));
    })->throws(InvalidArgumentException::class);
});

describe('prices (decision 58)', function (): void {
    it('records the price in force on the São Paulo date', function (): void {
        $newer = AudioFakes::price('2026-12-10', '0.300000');
        $older = ProviderPrice::query()->where('valid_from', '2026-12-01')->sole();
        AudioFakes::fakeApi();
        // 01:30 UTC on the 10th is still the 9th in São Paulo.
        $this->travelTo(CarbonImmutable::parse('2026-12-10 01:30:00', 'UTC'));

        $video = production()->start(AudioFakes::revision());

        expect(CostLedger::query()->where('video_id', $video->getKey())->pluck('provider_price_id')->unique()->all())->toBe([$older->getKey()]);

        $this->travelTo(CarbonImmutable::parse('2026-12-10 03:30:00', 'UTC'));
        production()->redo(stepOf($video, 's001'));

        expect(CostLedger::query()->where('pipeline_step_id', stepOf($video, 's001')->getKey())->latest('id')->first()?->provider_price_id)
            ->toBe($newer->getKey());
    });
});
