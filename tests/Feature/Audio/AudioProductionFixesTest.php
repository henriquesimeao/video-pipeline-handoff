<?php

declare(strict_types=1);

use App\Domain\Audio\ApprovalNotNeeded;
use App\Domain\Audio\AudioProduction;
use App\Domain\Audio\AudioStepAlreadyQueued;
use App\Domain\Audio\AudioStepMarkers;
use App\Domain\Audio\ElevenLabs\Alignment;
use App\Domain\Audio\ElevenLabs\ElevenLabsAccount;
use App\Domain\Audio\ElevenLabs\TtsRequest;
use App\Domain\Audio\ElevenLabs\TtsResult;
use App\Domain\Audio\NarrationAssembler;
use App\Domain\Audio\PauseReason;
use App\Domain\Audio\ProductionBlocked;
use App\Domain\Audio\SceneAudioFiles;
use App\Domain\Audio\SceneAudioGenerator;
use App\Domain\Audio\ScriptScene;
use App\Domain\Audio\ScriptScenes;
use App\Domain\Audio\Wav;
use App\Domain\Captions\SceneAlignmentFile;
use App\Domain\Production\VideoProduction;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoStatus;
use App\Events\VideoAudioCompleted;
use App\Jobs\Audio\GenerateSceneAudio;
use App\Models\Asset;
use App\Models\BudgetApproval;
use App\Models\Channel;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\ProviderPrice;
use App\Models\ProviderQuotaApproval;
use App\Models\User;
use App\Models\Video;
use App\Models\Voice;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\TimeoutExceededException;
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
    config()->set('services.elevenlabs.key', 'sk_test_fixes');
    AudioFakes::price();
    AudioFakes::fakeApi();
});

function fixes(): AudioProduction
{
    return app(AudioProduction::class);
}

function gates(): VideoProduction
{
    return app(VideoProduction::class);
}

function fixStep(Video $video, string $sceneKey): PipelineStep
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('scene_key', $sceneKey)->firstOrFail();
}

/**
 * @return list<PipelineStepStatus>
 */
function fixStatuses(Video $video): array
{
    $order = array_flip(AudioFakes::EXAMPLE_SCENES);

    return PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Audio)->get()
        ->sortBy(fn (PipelineStep $step): int => $order[$step->scene_key])
        ->map(fn (PipelineStep $step): PipelineStepStatus => $step->status)
        ->values()
        ->all();
}

function runStep(Video $video, string $sceneKey, ?int $attempt = null): GenerateSceneAudio
{
    $job = (new GenerateSceneAudio(fixStep($video, $sceneKey)->getKey()))->withFakeQueueInteractions();
    if ($attempt !== null) {
        $job->job->attempts = $attempt;
    }
    $job->handle(app(SceneAudioGenerator::class));

    return $job;
}

describe('H1 — scenes without section', function (): void {
    it('normalises a missing or null section to "" and writes "" in the alignment file', function (): void {
        $scenes = ScriptScenes::fromPayload(['scenes' => [
            ['scene_id' => 'a', 'narration' => 'One.'],
            ['scene_id' => 'b', 'narration' => 'Two.', 'section' => null],
            ['scene_id' => 'c', 'narration' => 'Three.', 'section' => ''],
            ['scene_id' => 'd', 'narration' => 'Four.', 'section' => 'Next'],
        ]]);
        $style = Channel::factory()->make()->audioStyle();

        expect(array_map(fn (ScriptScene $scene): string => $scene->section, $scenes->scenes))->toBe(['', '', '', 'Next'])
            ->and(array_map(fn (ScriptScene $scene): int => $scenes->pauseBeforeMs($scene, $style), $scenes->scenes))->toBe([0, 300, 300, 700]);

        $voice = Voice::factory()->make(['model_id' => 'eleven_multilingual_v2', 'language' => 'en-US']);
        $request = TtsRequest::forScene($voice, 'a', 'One.', null, null, null);
        $result = new TtsResult(str_repeat("\0\0", 441), null, null, null, 4, 4, 10);
        $file = json_decode(SceneAudioFiles::alignmentJson($scenes->scenes[0], $request, $result), true);

        expect($file['section'])->toBe('');
    });

    it('reads alignment files with a null or missing section as ""', function (): void {
        $file = ['version' => 1, 'scene_id' => 's001', 'section' => null, 'narration' => 'Hi.', 'text_sent' => 'Hi.',
            'tag_prefix_length' => 0, 'duration_ms' => 100, 'request_id' => null, 'alignment' => null, 'normalized_alignment' => null];

        expect(SceneAlignmentFile::fromJson((string) json_encode($file))->section)->toBe('');

        unset($file['section']);
        expect(SceneAlignmentFile::fromJson((string) json_encode($file))->section)->toBe('');
    });
});

describe('L8 — sample rate', function (): void {
    it('writes the WAV at the rate of the result', function (): void {
        $voice = Voice::factory()->make(['model_id' => 'eleven_multilingual_v2', 'language' => 'en-US']);
        $scene = new ScriptScene(0, 's001', 'Intro', 'Hi.', null);
        $request = TtsRequest::forScene($voice, 's001', 'Hi.', null, null, null);
        $pcm = str_repeat(pack('v', 1), 24_000);
        $result = new TtsResult($pcm, Alignment::fromApi(null), null, null, 3, 3, TtsResult::pcmDurationMs($pcm, 24_000), 24_000);

        $written = SceneAudioFiles::write($scene, $request, $result);
        $wav = (string) Storage::disk('local')->get($written->audioPath);

        expect(unpack('V', substr($wav, 24, 4))[1])->toBe(24_000)
            ->and(Wav::durationMs($wav))->toBe(1_000);
    });
});

describe('H3 — a chain never stops on a scene', function (): void {
    it('marks the scene failed on an unexpected exception and runs the next ones', function (): void {
        AudioFakes::fakeApi(function (Request $request, int $number): mixed {
            if ($number === 4) {
                throw new RuntimeException('boom on s004');
            }

            return AudioFakes::ttsSuccess($request, "req-{$number}");
        });

        $video = fixes()->start(AudioFakes::revision('eleven_multilingual_v2'));

        expect(fixStatuses($video))->toBe([
            PipelineStepStatus::Done, PipelineStepStatus::Done, PipelineStepStatus::Done,
            PipelineStepStatus::Failed, PipelineStepStatus::Done, PipelineStepStatus::Done,
        ])
            ->and(fixStep($video, 's004')->error)->toContain('Erro inesperado')
            // The call that threw is not recorded by the fake: s001–s003, s005, s006.
            ->and(AudioFakes::ttsRequests())->toHaveCount(5)
            ->and(app(AudioStepMarkers::class)->chainRunning($video->getKey()))->toBeFalse();
    });

    it('does not fail the job on timeout, and failed() marks the step and dispatches the rest of the chain', function (): void {
        Bus::fake();
        $video = fixes()->start(AudioFakes::revision('eleven_multilingual_v2'));
        $ids = array_map(fn (string $key): string => fixStep($video, $key)->getKey(), ['s001', 's002', 's003']);
        $job = (new GenerateSceneAudio($ids[0], false, 'token'))->chain([new GenerateSceneAudio($ids[1], false, 'token'), new GenerateSceneAudio($ids[2], false, 'token')]);

        expect($job->failOnTimeout)->toBeFalse()
            ->and($job->timeout)->toBe(200);

        $job->failed(new TimeoutExceededException('timed out'));

        expect(fixStep($video, 's001')->status)->toBe(PipelineStepStatus::Failed)
            ->and(fixStep($video, 's001')->error)->toBe('A geração desta cena passou do tempo limite (200 s) em todas as tentativas. Use «Tentar de novo».')
            ->and(app(AudioStepMarkers::class)->isQueued($ids[0]))->toBeFalse();
        Bus::assertDispatched(GenerateSceneAudio::class, fn (GenerateSceneAudio $next): bool => $next->stepId === $ids[1] && count($next->chained) === 1);
    });

    it('ends the chain when its last job fails', function (): void {
        Bus::fake();
        $video = fixes()->start(AudioFakes::revision('eleven_multilingual_v2'));
        $markers = app(AudioStepMarkers::class);
        $token = (string) Cache::get(AudioStepMarkers::chainKey($video->getKey()));

        (new GenerateSceneAudio(fixStep($video, 's006')->getKey(), false, $token))->failed(new RuntimeException('x'));

        expect($markers->chainRunning($video->getKey()))->toBeFalse()
            ->and(fixStep($video, 's006')->status)->toBe(PipelineStepStatus::Failed);
    });
});

describe('M1 — a redelivered job waits for a running attempt', function (): void {
    it('derives the stale threshold from the Redis retry_after', function (): void {
        expect(SceneAudioGenerator::staleRunningSeconds())->toBe(270);

        config()->set('queue.connections.redis.retry_after', 400);

        expect(SceneAudioGenerator::staleRunningSeconds())->toBe(430);
    });

    it('releases until the running attempt is stale, then takes over', function (): void {
        Bus::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00:00', 'UTC'));
        $video = fixes()->start(AudioFakes::revision());
        $step = fixStep($video, 's001');
        $step->forceFill(['status' => PipelineStepStatus::Running, 'attempts' => 1, 'started_at' => now()->subSeconds(250)])->save();

        $job = runStep($video, 's001', attempt: 2);

        $job->assertReleased(delay: 20)->assertNotFailed();
        expect(AudioFakes::ttsRequests())->toBe([])
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Running)
            ->and(app(AudioStepMarkers::class)->isQueued($step->getKey()))->toBeTrue();

        $this->travel(21)->seconds();
        $job = runStep($video, 's001', attempt: 3);

        $job->assertNotReleased();
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($step->attempts)->toBe(2)
            ->and(AudioFakes::ttsRequests())->toHaveCount(1)
            ->and(app(AudioStepMarkers::class)->isQueued($step->getKey()))->toBeFalse();
    });
});

describe('M2 — time budget of the job', function (): void {
    it('reads the subscription with a 10 s timeout inside the quota lock', function (): void {
        Bus::fake();
        $timeouts = [];
        AudioFakes::fakeApi(subscription: function (Request $request, array $options) use (&$timeouts): mixed {
            $timeouts[] = $options['timeout'] ?? null;

            return Http::response(AudioFakes::subscription());
        });
        $video = fixes()->start(AudioFakes::revision());
        Cache::forget(ElevenLabsAccount::CACHE_KEY);
        $timeouts = [];

        runStep($video, 's001');

        expect($timeouts)->toBe([10]);
    });

    it('keeps every wait inside the job timeout, and the timeout below retry_after and the stale threshold', function (): void {
        $job = new GenerateSceneAudio('x');
        $waits = SceneAudioGenerator::QUOTA_LOCK_WAIT_SECONDS + ElevenLabsAccount::JOB_TIMEOUT_SECONDS
            + (int) config('services.elevenlabs.timeout') + NarrationAssembler::LOCK_WAIT_SECONDS;

        expect($waits)->toBeLessThan($job->timeout)
            ->and($job->timeout)->toBeLessThan((int) config('queue.connections.redis.retry_after'))
            ->and((int) config('queue.connections.redis.retry_after'))->toBeLessThan(SceneAudioGenerator::staleRunningSeconds())
            ->and(SceneAudioGenerator::QUOTA_LOCK_SECONDS)->toBeGreaterThan(ElevenLabsAccount::JOB_TIMEOUT_SECONDS);
    });
});

describe('M3 — «Retomar» without approval', function (): void {
    it('resumes a budget pause once the channel budget covers it, writing no approval', function (): void {
        $revision = AudioFakes::revision(channel: ['budget_long_usd' => '0.05']);
        $video = fixes()->start($revision)->refresh();
        expect($video->status)->toBe(VideoStatus::PausedBudget);

        $refused = gates()->resumeWithoutApproval($video);
        expect($refused->resumed)->toBeFalse()
            ->and($refused->reasons[0])->toStartWith('O orçamento ainda não cobre o previsto')
            ->and($refused->reasons[0])->toContain('«Aprovar novo teto»')
            ->and(fixStatuses($video))->each->toBe(PipelineStepStatus::Paused);

        Channel::query()->findOrFail($video->resolveChannel()->getKey())->update(['budget_long_usd' => '20.00']);
        $attempt = gates()->resumeWithoutApproval($video->refresh());

        expect($attempt->resumed)->toBeTrue()
            ->and($attempt->queued)->toBe(6)
            ->and(fixStatuses($video))->each->toBe(PipelineStepStatus::Done)
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing)
            ->and(BudgetApproval::query()->count())->toBe(0);
    });

    it('resumes a quota pause once the credits renewed, writing no approval', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 599_950)));
        $video = fixes()->start(AudioFakes::revision())->refresh();
        expect(PauseReason::of(fixStep($video, 's001')->error))->toBe(PauseReason::Quota);

        $refused = gates()->resumeWithoutApproval($video);
        expect($refused->resumed)->toBeFalse()
            ->and($refused->reasons)->toHaveCount(1)
            ->and($refused->reasons[0])->toContain('«Liberar créditos extras»');

        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 0)));
        app(ElevenLabsAccount::class)->forget();

        expect(gates()->resumeWithoutApproval($video)->resumed)->toBeTrue()
            ->and(fixStatuses($video))->each->toBe(PipelineStepStatus::Done)
            ->and(ProviderQuotaApproval::query()->count())->toBe(0);
    });

    it('explains that the plan has no cycle date when ElevenLabs gives none', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 599_950, resetUnix: null)));
        $video = fixes()->start(AudioFakes::revision());

        $attempt = gates()->resumeWithoutApproval($video);

        expect($attempt->resumed)->toBeFalse()
            ->and($attempt->reasons[0])->toContain('o plano não informa a data de renovação do ciclo')
            ->and($attempt->reasons[0])->toContain('verifique o plano da conta');
    });

    it('says so when nothing is paused', function (): void {
        Bus::fake();
        $attempt = gates()->resumeWithoutApproval(fixes()->start(AudioFakes::revision()));

        expect($attempt->resumed)->toBeFalse()
            ->and($attempt->reasons)->toBe(['Nenhuma etapa deste vídeo está pausada nem parada sem job na fila.']);
    });
});

describe('M4 — approvals are serialised and checked again', function (): void {
    it('writes nothing on a second budget approval', function (): void {
        $video = fixes()->start(AudioFakes::revision(channel: ['budget_long_usd' => '0.05']));
        $limit = gates()->suggestedLimit($video);
        $user = User::factory()->create();

        gates()->approveBudget($video, $limit, $user);

        expect(fn () => gates()->approveBudget($video, $limit, $user))->toThrow(ApprovalNotNeeded::class, 'Já aprovado')
            ->and(BudgetApproval::query()->count())->toBe(1);
    });

    it('writes nothing on a second quota approval, and resumes a video already covered by it', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 599_950)));
        $first = fixes()->start(AudioFakes::revision());
        $bus = Bus::fake();
        $second = fixes()->start(AudioFakes::revision());
        Bus::swap($bus->dispatcher);
        // The second video's scenes are paused too, as if they had run.
        PipelineStep::query()->where('video_id', $second->getKey())->where('step', 'audio')->get()
            ->each(fn (PipelineStep $step): bool => $step->forceFill(['status' => PipelineStepStatus::Paused, 'error' => PauseReason::Quota->prefix().' x'])->save());
        Cache::flush();
        $user = User::factory()->create();
        $generous = 1_000_000;

        // Generous enough for both videos; the first approval is written once.
        gates()->approveQuota($first, $generous, $user);

        expect(fn () => gates()->approveQuota($first, $generous, $user))->toThrow(ApprovalNotNeeded::class, 'nenhuma etapa deste vídeo está pausada pela cota')
            ->and(ProviderQuotaApproval::query()->count())->toBe(1);

        try {
            gates()->approveQuota($second, $generous, $user);
            $this->fail('Expected ApprovalNotNeeded.');
        } catch (ApprovalNotNeeded $covered) {
            expect($covered->resumed)->toBeTrue();
        }

        expect(ProviderQuotaApproval::query()->count())->toBe(1)
            ->and(PipelineStep::query()->where('video_id', $second->getKey())->where('status', PipelineStepStatus::Paused)->count())->toBe(0);
    });
});

describe('M5 — «Tentar de novo» after «Refazer áudio»', function (): void {
    it('generates again after a failed redo', function (): void {
        $video = fixes()->start(AudioFakes::revision());
        $step = fixStep($video, 's002');
        $old = Asset::query()->where('pipeline_step_id', $step->getKey())->where('type', AssetType::Audio)->sole();
        AudioFakes::fakeApi(fn (): mixed => Http::response(['detail' => ['code' => 'invalid_voice_settings', 'message' => 'bad']], 422));

        fixes()->redo($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and(app(AudioStepMarkers::class)->forceRequested($step->getKey()))->toBeTrue();

        AudioFakes::fakeApi();
        fixes()->retry($step);

        $new = Asset::query()->where('video_id', $video->getKey())->where('scene_key', 's002')->where('type', AssetType::Audio)->sole();
        // 6 at «Produzir», the refused redo, and the new generation.
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(AudioFakes::ttsRequests())->toHaveCount(8)
            ->and($new->getKey())->not->toBe($old->getKey())
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(2)
            ->and(app(AudioStepMarkers::class)->forceRequested($step->getKey()))->toBeFalse();
    });

    it('records the cost of a redo whose cost was not recorded, without calling again', function (): void {
        $video = fixes()->start(AudioFakes::revision());
        $step = fixStep($video, 's003');
        $today = CarbonImmutable::now('America/Sao_Paulo')->toDateString();
        // While the (paid) call is in flight, a price that is not per credit comes into force: recording fails.
        AudioFakes::fakeApi(function (Request $request, int $number) use ($today): mixed {
            ProviderPrice::factory()->create([
                'provider' => 'elevenlabs', 'sku' => 'tts-credit', 'unit_type' => '1k chars', 'unit_price_usd' => '0.165000', 'valid_from' => $today,
            ]);

            return AudioFakes::ttsSuccess($request, "redo-{$number}");
        });

        fixes()->redo($step);

        $audio = Asset::query()->where('video_id', $video->getKey())->where('scene_key', 's003')->where('type', AssetType::Audio)->sole();
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toStartWith('O áudio foi gerado e guardado, mas o custo não foi registrado.')
            ->and($audio->meta['request_id'])->toBe('redo-1')
            ->and($audio->meta['cost_ledger_id'])->toBeNull()
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(1)
            ->and(app(AudioStepMarkers::class)->forceRequested($step->getKey()))->toBeFalse();

        ProviderPrice::query()->where('valid_from', $today)->sole()->delete();
        AudioFakes::fakeApi();
        fixes()->retry($step);

        $ledger = CostLedger::query()->where('pipeline_step_id', $step->getKey())->get();
        // 6 at «Produzir» and the redo: «Tentar de novo» did not call again.
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(AudioFakes::ttsRequests())->toHaveCount(7)
            ->and($ledger)->toHaveCount(2)
            ->and($audio->refresh()->meta['cost_ledger_id'])->toBeIn($ledger->pluck('id')->all());
    });
});

describe('L1/L2 — queue markers', function (): void {
    it('does not queue steps that are already queued or waiting a retry', function (): void {
        Bus::fake();
        $video = fixes()->start(AudioFakes::revision('eleven_v3'));

        expect(fixes()->dispatch($video))->toBe(0);

        // s001 waits for a retry: still queued.
        AudioFakes::fakeApi(fn (): mixed => Http::response(['detail' => 'busy'], 503));
        runStep($video, 's001')->assertReleased(delay: 10);
        expect(fixStep($video, 's001')->status)->toBe(PipelineStepStatus::Pending)
            ->and(fixes()->dispatch($video))->toBe(0);

        app(AudioStepMarkers::class)->release(fixStep($video, 's002')->getKey());
        expect(fixes()->dispatch($video))->toBe(1);
        Bus::assertBatchCount(2);
    });

    it('never runs two chains for the same video', function (): void {
        Bus::fake();
        $video = fixes()->start(AudioFakes::revision('eleven_multilingual_v2'));
        $s001 = fixStep($video, 's001');
        $s001->forceFill(['status' => PipelineStepStatus::Paused, 'error' => PauseReason::Budget->prefix().' x'])->save();
        app(AudioStepMarkers::class)->release($s001->getKey());

        expect(fixes()->resume($video))->toBe(1);

        Bus::assertChained(array_fill(0, 6, GenerateSceneAudio::class));
        Bus::assertDispatchedTimes(GenerateSceneAudio::class, 2);
        Bus::assertDispatched(GenerateSceneAudio::class, fn (GenerateSceneAudio $job): bool => $job->stepId === $s001->getKey() && $job->chained === []);
    });

    it('refuses «Refazer áudio» and «Tentar de novo» while a job for the scene is queued', function (): void {
        Bus::fake();
        $video = fixes()->start(AudioFakes::revision());
        $step = fixStep($video, 's001');
        $step->forceFill(['status' => PipelineStepStatus::Done])->save();

        expect(fn () => fixes()->redo($step))->toThrow(AudioStepAlreadyQueued::class, 'A cena s001 já está na fila');

        $step->forceFill(['status' => PipelineStepStatus::Failed])->save();
        expect(fn () => fixes()->retry($step))->toThrow(AudioStepAlreadyQueued::class)
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Failed);
        // Only the head of the chain queued by «Produzir».
        Bus::assertDispatchedTimes(GenerateSceneAudio::class, 1);
    });

    it('does not rely on ShouldBeUnique', function (): void {
        expect(new GenerateSceneAudio('x'))->not->toBeInstanceOf(ShouldBeUnique::class);
    });
});

describe('L3 — completion errors', function (): void {
    it('keeps the last scene done and shows the problem when a scene file is missing', function (): void {
        Bus::fake();
        $video = fixes()->start(AudioFakes::revision());
        foreach (array_slice(AudioFakes::EXAMPLE_SCENES, 0, 5) as $key) {
            runStep($video, $key);
        }
        Storage::disk('local')->delete(Asset::query()->where('video_id', $video->getKey())->where('scene_key', 's002')->where('type', AssetType::Audio)->sole()->path);

        runStep($video, 's006')->assertNotFailed();

        expect(fixStep($video, 's006')->status)->toBe(PipelineStepStatus::Done)
            ->and(app(NarrationAssembler::class)->narration($video))->toBeNull()
            ->and(app(NarrationAssembler::class)->problem($video))->toContain('o arquivo da cena s002 não está no disco');
        Event::assertNotDispatched(VideoAudioCompleted::class);
    });

    it('catches a build error, then clears the problem after a successful completion', function (): void {
        Bus::fake();
        $video = fixes()->start(AudioFakes::revision());
        foreach (array_slice(AudioFakes::EXAMPLE_SCENES, 0, 5) as $key) {
            runStep($video, $key);
        }
        $s003 = Asset::query()->where('video_id', $video->getKey())->where('scene_key', 's003')->where('type', AssetType::Audio)->sole();
        $original = (string) Storage::disk('local')->get($s003->path);
        Storage::disk('local')->put($s003->path, 'not a wav');

        runStep($video, 's006')->assertNotFailed();

        expect(fixStep($video, 's006')->status)->toBe(PipelineStepStatus::Done)
            ->and(fixStep($video, 's006')->error)->toBeNull()
            ->and(app(NarrationAssembler::class)->problem($video))->toStartWith('A narração completa não foi montada');

        Storage::disk('local')->put($s003->path, $original);
        expect(app(NarrationAssembler::class)->completeIfReady($video))->toBeTrue()
            ->and(app(NarrationAssembler::class)->problem($video))->toBeNull();
    });
});

describe('L6/L7 — «Produzir»', function (): void {
    it('is blocked below the Pro plan (no pcm_44100)', function (string $tier): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response([...AudioFakes::subscription(), 'tier' => $tier]));
        $revision = AudioFakes::revision();

        expect(fixes()->blockers($revision))->toContain(sprintf(
            'O plano da ElevenLabs («%s») não gera áudio em 44,1 kHz (pcm_44100), o formato de produção: assine o Pro ou superior antes de produzir (decisão 66), ou use «Produzir em modo teste».',
            $tier,
        ));

        fixes()->start($revision);
    })->with(['free', 'starter', 'creator'])->throws(ProductionBlocked::class, 'pcm_44100');

    it('is allowed on Pro and above, and when the plan cannot be read', function (array $subscription): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(...$subscription));

        expect(fixes()->blockers(AudioFakes::revision()))->toBe([]);
    })->with([
        'pro' => [[AudioFakes::subscription()]],
        'scale' => [[[...AudioFakes::subscription(), 'tier' => 'scale']]],
        'unavailable' => [[['detail' => 'down'], 503]],
    ]);

    it('refuses a second «Produzir» of the revision while one runs', function (): void {
        Bus::fake();
        $revision = AudioFakes::revision();
        $lock = Cache::lock(AudioProduction::produceLockKey($revision->getKey()), 30);
        $lock->get();

        expect(fn () => fixes()->start($revision))->toThrow(ProductionBlocked::class, 'já está sendo enviada para produção')
            ->and(Video::query()->count())->toBe(0);

        $lock->release();
        fixes()->start($revision);
        expect(Video::query()->count())->toBe(1);
    });
});
