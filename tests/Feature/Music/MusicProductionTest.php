<?php

declare(strict_types=1);

use App\Domain\Audio\ElevenLabs\ElevenLabsAccount;
use App\Domain\Audio\PauseReason;
use App\Domain\Audio\SceneAudioGenerator;
use App\Domain\Costs\QuotaGate;
use App\Domain\Costs\VideoBudget;
use App\Domain\Music\MusicAssets;
use App\Domain\Music\MusicGenerator;
use App\Domain\Music\MusicProduction;
use App\Domain\Music\MusicPromptBuilder;
use App\Domain\Music\MusicTrack;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoStatus;
use App\Jobs\Music\GenerateMusic;
use App\Models\Asset;
use App\Models\Channel;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\ProviderPrice;
use App\Models\User;
use App\Models\Video;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AudioFakes;
use Tests\Support\MusicFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config()->set('services.elevenlabs.key', 'sk_test_music');
    MusicFakes::price();
});

function music(): MusicProduction
{
    return app(MusicProduction::class);
}

function musicStepOf(Video $video): PipelineStep
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Music)->sole();
}

function runMusicJob(PipelineStep $step): GenerateMusic
{
    $job = (new GenerateMusic((string) $step->getKey()))->withFakeQueueInteractions();
    $job->handle(app(MusicGenerator::class));

    return $job;
}

describe('prompt', function (): void {
    it('joins mood, energy words and the default suffix', function (string $energy, string $words): void {
        $channel = Channel::factory()->create(['style' => []]);

        expect(MusicPromptBuilder::for(['mood' => 'curious, light', 'energy' => $energy], $channel))
            ->toBe("curious, light mood, {$words}, ".MusicPromptBuilder::DEFAULT_SUFFIX);
    })->with([
        'low' => ['low', 'slow tempo, calm and gentle'],
        'medium' => ['medium', 'moderate tempo, steady pulse'],
        'high' => ['high', 'upbeat tempo, energetic drive'],
    ]);

    it('uses the channel suffix from style.music.prompt_suffix', function (): void {
        $channel = Channel::factory()->create(['style' => ['music' => ['prompt_suffix' => "  lo-fi piano,\n no vocals  "]]]);

        expect(MusicPromptBuilder::for(['mood' => 'calm'], $channel))->toBe('calm mood, lo-fi piano, no vocals');
    });

    it('leaves out missing or unknown parts and cleans control characters', function (): void {
        $channel = Channel::factory()->create(['style' => ['music' => ['prompt_suffix' => '   ']]]);

        expect(MusicPromptBuilder::for([], $channel))->toBe(MusicPromptBuilder::DEFAULT_SUFFIX)
            ->and(MusicPromptBuilder::for(['energy' => 'extreme'], $channel))->toBe(MusicPromptBuilder::DEFAULT_SUFFIX)
            ->and(MusicPromptBuilder::for(['mood' => "dark\u{0000}\u{200B}\tmoody", 'energy' => 'low'], $channel))
            ->toBe('dark moody mood, slow tempo, calm and gentle, '.MusicPromptBuilder::DEFAULT_SUFFIX)
            ->and(mb_strlen(MusicPromptBuilder::for(['mood' => str_repeat('a', 500)], $channel)))
            ->toBe(200 + mb_strlen(' mood, '.MusicPromptBuilder::DEFAULT_SUFFIX));
    });
});

describe('start', function (): void {
    it('creates one music step with the estimate in credits and queues it on «audio»', function (): void {
        Bus::fake();
        $video = MusicFakes::video();

        $step = music()->start($video);

        expect($step)->not->toBeNull()
            ->and($step->step)->toBe(PipelineStepName::Music)
            ->and($step->scene_key)->toBeNull()
            ->and($step->status)->toBe(PipelineStepStatus::Pending)
            ->and($step->estimated_cost_usd)->toBe(MusicFakes::COST);
        Bus::assertDispatched(GenerateMusic::class, fn (GenerateMusic $job): bool => $job->stepId === $step->getKey() && $job->queue === 'audio');
    });

    it('returns the existing step instead of creating another', function (): void {
        Bus::fake();
        $video = MusicFakes::video();

        $first = music()->start($video);
        $second = music()->start($video);

        expect($second?->getKey())->toBe($first?->getKey())
            ->and(PipelineStep::query()->where('step', PipelineStepName::Music)->count())->toBe(1);
    });

    it('makes no track when the script has no music', function (): void {
        Bus::fake();
        $revision = AudioFakes::revision();
        $payload = $revision->payload;
        unset($payload['music']);
        $revision = $revision->replicate()->fill(['revision' => 2, 'payload' => $payload, 'checksum' => str_repeat('b', 64)]);
        $revision->save();

        expect(music()->start(MusicFakes::video($revision)))->toBeNull()
            ->and(PipelineStep::query()->where('step', PipelineStepName::Music)->count())->toBe(0);
        Bus::assertNotDispatched(GenerateMusic::class);
    });

    it('has no estimate without a music-credit price', function (): void {
        Bus::fake();
        ProviderPrice::query()->each(fn (ProviderPrice $price): ?bool => $price->delete());

        expect(music()->start(MusicFakes::video())?->estimated_cost_usd)->toBeNull();
    });
});

describe('generation', function (): void {
    it('composes the track, saves the binary response, the asset and the ledger in credits', function (): void {
        MusicFakes::fakeApi();
        $video = MusicFakes::video();

        $step = music()->start($video)?->refresh();

        $requests = MusicFakes::musicRequests();
        expect($requests)->toHaveCount(1);
        $request = $requests[0];
        $track = MusicTrack::for($video);

        expect($request->method())->toBe('POST')
            ->and($request->url())->toBe('https://api.elevenlabs.io/v1/music?output_format=mp3_48000_192')
            ->and($request->header('xi-api-key'))->toBe(['sk_test_music'])
            ->and($request->data())->toBe([
                'prompt' => 'curious, light mood, moderate tempo, steady pulse, '.MusicPromptBuilder::DEFAULT_SUFFIX,
                'music_length_ms' => 150_000,
                'model_id' => 'music_v2_5',
                'force_instrumental' => true,
            ]);

        $asset = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Music)->sole();
        $bytes = (string) Storage::disk('local')->get($asset->path);

        expect($step?->status)->toBe(PipelineStepStatus::Done)
            ->and($step?->attempts)->toBe(1)
            ->and($asset->path)->toMatch('#^music/'.$track?->inputHash().'/[0-9a-z]{26}\.mp3$#')
            ->and($asset->scene_key)->toBeNull()
            ->and($asset->pipeline_step_id)->toBe($step?->getKey())
            ->and($asset->input_hash)->toBe($track?->inputHash())
            ->and($bytes)->toBe(MusicFakes::mp3('mreq-1'))
            ->and($asset->checksum)->toBe(hash('sha256', $bytes))
            ->and($asset->meta)->toBeJsonEquivalentTo([
                'prompt' => $track?->prompt,
                'model' => 'music_v2_5',
                'length_ms' => 150_000,
                'format' => 'mp3_48000_192',
                'mime' => 'audio/mpeg',
                'request_id' => 'mreq-1',
                'billed_credits' => MusicFakes::CREDITS,
                'reused_from_asset_id' => null,
            ]);

        $ledger = CostLedger::query()->sole();
        expect($ledger->provider)->toBe('elevenlabs')
            ->and($ledger->operation)->toBe('music')
            ->and($ledger->units)->toBe('2250.0000')
            ->and($ledger->unit_type)->toBe('credits')
            ->and($ledger->cost_usd)->toBe(MusicFakes::COST)
            ->and($ledger->pipeline_step_id)->toBe($step?->getKey())
            ->and($ledger->video_id)->toBe($video->getKey())
            ->and(ProviderPrice::query()->findOrFail($ledger->provider_price_id)->sku)->toBe('music-credit');
    });

    it('uses the price in force on the São Paulo date', function (): void {
        // 2026-12-10 01:30 UTC is still the 9th in São Paulo: the price valid from the 10th is not in force yet.
        $this->travelTo(new DateTimeImmutable('2026-12-10 01:30:00', new DateTimeZone('UTC')));
        $newer = MusicFakes::price(validFrom: '2026-12-10', unitPrice: '1.000000');
        MusicFakes::fakeApi();

        music()->start(MusicFakes::video());

        expect(CostLedger::query()->sole()->provider_price_id)->not->toBe($newer->getKey())
            ->and(CostLedger::query()->sole()->cost_usd)->toBe(MusicFakes::COST);
    });

    it('reuses the track in another video of the same channel, without calling or paying', function (): void {
        MusicFakes::fakeApi();
        $revision = AudioFakes::revision();
        $first = MusicFakes::video($revision);
        music()->start($first);
        $original = Asset::query()->where('video_id', $first->getKey())->where('type', AssetType::Music)->sole();

        $second = MusicFakes::video(MusicFakes::nextRevision($revision));
        $step = music()->start($second)?->refresh();
        $reused = Asset::query()->where('video_id', $second->getKey())->where('type', AssetType::Music)->sole();

        expect(MusicFakes::musicRequests())->toHaveCount(1)
            ->and($step?->status)->toBe(PipelineStepStatus::Done)
            ->and($step?->estimated_cost_usd)->toBe('0.0000')
            ->and($reused->path)->toBe($original->path)
            ->and($reused->checksum)->toBe($original->checksum)
            ->and($reused->meta['reused_from_asset_id'])->toBe($original->getKey())
            ->and(CostLedger::query()->count())->toBe(1);
    });

    it('does not reuse a track of another channel', function (): void {
        MusicFakes::fakeApi();
        music()->start(MusicFakes::video());

        $other = MusicFakes::video(AudioFakes::revision());
        expect(music()->estimate($other))->toBe(MusicFakes::COST);

        music()->start($other);

        expect(MusicFakes::musicRequests())->toHaveCount(2)
            ->and(CostLedger::query()->count())->toBe(2);
    });

    it('generates again when the reused file is gone', function (): void {
        MusicFakes::fakeApi();
        $revision = AudioFakes::revision();
        music()->start(MusicFakes::video($revision));
        Storage::disk('local')->deleteDirectory('music');

        music()->start(MusicFakes::video(MusicFakes::nextRevision($revision)));

        expect(MusicFakes::musicRequests())->toHaveCount(2);
    });
});

describe('gates', function (): void {
    it('pauses on the video budget, then approves a new limit and resumes', function (): void {
        $revision = AudioFakes::revision(channel: ['budget_long_usd' => '0.10']);
        $video = MusicFakes::video($revision);
        MusicFakes::fakeApi();

        music()->start($video);
        $step = musicStepOf($video);

        expect($step->status)->toBe(PipelineStepStatus::Paused)
            ->and(PauseReason::of($step->error))->toBe(PauseReason::Budget)
            ->and($video->refresh()->status)->toBe(VideoStatus::PausedBudget)
            ->and(MusicFakes::musicRequests())->toHaveCount(0);

        app(VideoBudget::class)->approve($video, '1.00', User::factory()->create(), $step);
        expect(music()->resume($video))->toBeTrue();

        expect(musicStepOf($video)->status)->toBe(PipelineStepStatus::Done)
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing)
            ->and(MusicFakes::musicRequests())->toHaveCount(1)
            ->and(CostLedger::query()->count())->toBe(1);
    });

    it('shares the ElevenLabs quota with the audio steps running now, then resumes after extra credits', function (): void {
        // Another video's scene audio is being generated right now.
        $busy = MusicFakes::video();
        $running = PipelineStep::factory()->audio('s001')->running()->create(['video_id' => $busy->getKey()]);
        $audioCredits = app(SceneAudioGenerator::class)->creditsFor($running);

        // Enough for the track alone, not for the track plus the audio in flight.
        $used = 600_000 - MusicFakes::CREDITS - 1;
        MusicFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: $used)));
        $video = MusicFakes::video();

        music()->start($video);
        $step = musicStepOf($video);

        expect($audioCredits)->toBeGreaterThan(1)
            ->and($step->status)->toBe(PipelineStepStatus::Paused)
            ->and(PauseReason::of($step->error))->toBe(PauseReason::Quota)
            ->and($step->error)->toContain('a trilha musical precisa de 2.250 créditos')
            ->and($step->error)->toContain('em geração agora '.number_format($audioCredits, 0, ',', '.'))
            ->and($video->refresh()->status)->toBe(VideoStatus::PausedBudget)
            ->and(MusicFakes::musicRequests())->toHaveCount(0);

        // The same cycle approval the audio uses (decision 60) lets the music through.
        $quota = ElevenLabsAccount::quota(app(ElevenLabsAccount::class)->subscription(30));
        app(QuotaGate::class)->approve($quota, $audioCredits, User::factory()->create());
        Cache::forget(ElevenLabsAccount::CACHE_KEY);
        music()->resume($video);

        expect(musicStepOf($video)->status)->toBe(PipelineStepStatus::Done)
            ->and(MusicFakes::musicRequests())->toHaveCount(1);
    });

    it('counts the music steps running now in its own quota check', function (): void {
        $other = MusicFakes::video(AudioFakes::revision());
        PipelineStep::factory()->step(PipelineStepName::Music)->running()->create(['video_id' => $other->getKey()]);
        MusicFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 600_000 - MusicFakes::CREDITS)));
        $video = MusicFakes::video();

        music()->start($video);

        expect(musicStepOf($video)->status)->toBe(PipelineStepStatus::Paused)
            ->and(musicStepOf($video)->error)->toContain('em geração agora 2.250');
    });

    it('pauses asking to check the plan when the cycle reset is unknown', function (): void {
        MusicFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 599_000, resetUnix: null)));
        $video = MusicFakes::video();

        music()->start($video);

        expect(musicStepOf($video)->status)->toBe(PipelineStepStatus::Paused)
            ->and(musicStepOf($video)->error)->toStartWith(PauseReason::Quota->prefix())
            ->and(musicStepOf($video)->error)->toContain('verifique o plano da conta');
    });
});

describe('errors and retries', function (): void {
    it('releases on 429 respecting Retry-After, then records the cost once', function (): void {
        Bus::fake();
        $video = MusicFakes::video();
        $step = music()->start($video);
        MusicFakes::fakeApi(fn (Request $request, int $number): mixed => $number === 1
            ? Http::response(['detail' => ['code' => 'rate_limit_exceeded', 'message' => 'Too many']], 429, ['Retry-After' => '7'])
            : MusicFakes::success('mreq-ok'));

        $first = runMusicJob($step);

        $first->assertReleased(delay: 7);
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Pending)
            ->and($step->error)->toContain('Tentativa 1 falhou; nova tentativa em 7 s');

        $second = (new GenerateMusic((string) $step->getKey()))->withFakeQueueInteractions();
        $second->job->attempts = 2;
        $second->handle(app(MusicGenerator::class));

        $second->assertNotReleased();
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($step->attempts)->toBe(2)
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(1);
    });

    it('uses the backoff on a retryable error without Retry-After', function (int $attempt, int $delay): void {
        Bus::fake();
        $step = music()->start(MusicFakes::video());
        MusicFakes::fakeApi(fn (): mixed => Http::response(['detail' => 'boom'], 503));

        $job = (new GenerateMusic((string) $step?->getKey()))->withFakeQueueInteractions();
        $job->job->attempts = $attempt;
        $job->handle(app(MusicGenerator::class));

        $job->assertReleased(delay: $delay);
    })->with([[1, 10], [2, 30], [3, 60], [4, 120]]);

    it('fails a 422 at once with a pt_BR message, without the key', function (): void {
        Bus::fake();
        $video = MusicFakes::video();
        $step = music()->start($video);
        MusicFakes::fakeApi(fn (): mixed => Http::response([
            'detail' => [['loc' => ['body', 'music_length_ms'], 'msg' => 'value out of range', 'type' => 'value_error']],
        ], 422));

        $job = runMusicJob($step);

        $job->assertNotReleased();
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toBe('A ElevenLabs recusou o pedido da trilha musical. Detalhe: ElevenLabs HTTP 422 (value_error): value out of range')
            ->and($step->error)->not->toContain('sk_test_music')
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing)
            ->and(Asset::query()->count())->toBe(0)
            ->and(CostLedger::query()->count())->toBe(0);
    });

    it('fails a 200 response without audio as a server error', function (): void {
        Bus::fake();
        $step = music()->start(MusicFakes::video());
        MusicFakes::fakeApi(fn (): mixed => Http::response(['detail' => 'no audio'], 200));

        $job = (new GenerateMusic((string) $step?->getKey()))->withFakeQueueInteractions();
        $job->job->attempts = 5;
        $job->handle(app(MusicGenerator::class));

        expect($step?->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step?->error)->toContain('(invalid_response)');
    });

    it('keeps the file of a paid call when the cost cannot be recorded, and records it on retry', function (): void {
        $video = MusicFakes::video();
        // The price is removed while the (paid) call is in flight, so recording the cost fails afterwards.
        MusicFakes::fakeApi(function (Request $request, int $number): mixed {
            ProviderPrice::query()->each(fn (ProviderPrice $price): ?bool => $price->delete());

            return MusicFakes::success("mreq-{$number}");
        });

        $step = music()->start($video);

        expect($step?->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step?->error)->toStartWith('A trilha foi gerada e guardada, mas o custo não foi registrado. Sem preço vigente elevenlabs/music-credit')
            ->and(Asset::query()->where('pipeline_step_id', $step?->getKey())->count())->toBe(1)
            ->and(CostLedger::query()->count())->toBe(0);

        MusicFakes::price();
        music()->retry($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(MusicFakes::musicRequests())->toHaveCount(1)
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(1);
    });

    it('fails the step without a price, before calling', function (): void {
        Bus::fake();
        $step = music()->start(MusicFakes::video());
        ProviderPrice::query()->each(fn (ProviderPrice $price): ?bool => $price->delete());
        MusicFakes::fakeApi();

        runMusicJob($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toBe(MusicGenerator::missingPrice())
            ->and(MusicFakes::musicRequests())->toHaveCount(0);
    });

    it('refuses to retry a step that did not fail', function (): void {
        Bus::fake();
        $step = music()->start(MusicFakes::video());

        music()->retry($step);
    })->throws(InvalidArgumentException::class, 'Only a failed music step can be retried');

    it('skips a step that is already done', function (): void {
        Bus::fake();
        $step = music()->start(MusicFakes::video());
        $step->forceFill(['status' => PipelineStepStatus::Done])->save();
        MusicFakes::fakeApi();

        runMusicJob($step);

        expect(MusicFakes::musicRequests())->toHaveCount(0);
    });
});

describe('assets', function (): void {
    it('keeps a file still referenced by another video when the asset is replaced', function (): void {
        $assets = app(MusicAssets::class);
        $file = $assets->write(str_repeat('a', 64), 'bytes', 'mp3');
        $video = MusicFakes::video();
        $step = PipelineStep::factory()->step(PipelineStepName::Music)->create(['video_id' => $video->getKey()]);
        $other = Asset::factory()->create(['type' => AssetType::Music, 'scene_key' => null, 'path' => $file['path']]);
        $old = Asset::factory()->create(['video_id' => $video->getKey(), 'type' => AssetType::Music, 'scene_key' => null, 'path' => $file['path']]);

        $removed = $assets->attach($video, $step, str_repeat('a', 64), 'music/other.mp3', 'x', []);
        $assets->deleteUnreferencedFiles($removed);

        expect(Asset::query()->find($old->getKey()))->toBeNull()
            ->and(Asset::query()->find($other->getKey()))->not->toBeNull()
            ->and(Storage::disk('local')->exists($file['path']))->toBeTrue();
    });
});
