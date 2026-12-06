<?php

declare(strict_types=1);

use App\Domain\Audio\AudioProduction;
use App\Domain\Audio\ElevenLabs\TtsRequest;
use App\Domain\Audio\ProductionBlocked;
use App\Domain\Audio\SceneAudioGenerator;
use App\Domain\Production\VideoProduction;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Events\VideoAudioCompleted;
use App\Filament\Resources\Scripts\Pages\ViewScript;
use App\Filament\Resources\Videos\Pages\ListVideos;
use App\Filament\Resources\Videos\Pages\ViewVideo;
use App\Jobs\Visuals\GenerateThumbnailArt;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\ScriptRevision;
use App\Models\User;
use App\Models\Video;
use App\Models\Voice;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\AudioFakes;
use Tests\Support\MusicFakes;
use Tests\Support\VisualFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    Event::fake([VideoAudioCompleted::class]);
    config()->set('services.elevenlabs.key', 'sk_test_t14c_test_mode');
    config()->set('services.gemini.key', 'AIza-test-t14c');
    AudioFakes::price();
    MusicFakes::price();
    VisualFakes::price();
    $this->actingAs(User::factory()->create());
});

/**
 * ElevenLabs answers with a plan of `$tier` (null: the subscription call fails).
 */
function planTier(?string $tier): void
{
    AudioFakes::fakeApi(subscription: fn (): mixed => $tier === null
        ? Http::response(['detail' => 'down'], 503)
        : Http::response([...AudioFakes::subscription(), 'tier' => $tier]));
}

function testModeProduction(): VideoProduction
{
    return app(VideoProduction::class);
}

function testModeRevision(): ScriptRevision
{
    return AudioFakes::revision();
}

describe('«Produzir em modo teste» (decision 93)', function (): void {
    it('is offered on the free plan, where «Produzir» is blocked', function (): void {
        planTier('free');
        $revision = testModeRevision();

        Livewire::test(ViewScript::class, ['record' => $revision->script_id])
            ->assertActionDisabled('produce')
            ->assertActionVisible('produceTest')
            ->assertActionEnabled('produceTest')
            ->mountAction('produceTest')
            ->assertMountedActionModalSee('24 kHz')
            ->assertMountedActionModalSee('sem upload')
            ->assertMountedActionModalSee('nunca poderá ser enviado ao YouTube')
            ->assertMountedActionModalSee('sem trilha (plano free)');
    });

    it('is not offered on Pro, nor when the plan cannot be read (today\'s behaviour)', function (?string $tier): void {
        planTier($tier);
        $revision = testModeRevision();

        Livewire::test(ViewScript::class, ['record' => $revision->script_id])
            ->assertActionEnabled('produce')
            ->assertActionHidden('produceTest');
    })->with(['pro' => 'pro', 'unreadable' => null]);

    it('creates a test video without a music step on the free plan', function (): void {
        Bus::fake();
        planTier('free');

        Livewire::test(ViewScript::class, ['record' => testModeRevision()->script_id])
            ->callAction('produceTest')
            ->assertNotified('Produção em modo teste iniciada');

        $video = Video::query()->sole();
        expect($video->test_mode)->toBeTrue()
            ->and($video->canUpload())->toBeFalse()
            ->and(PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Music)->exists())->toBeFalse()
            ->and(PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Audio)->count())->toBe(6)
            ->and(PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Seo)->exists())->toBeTrue();
    });

    it('keeps the music on a paid plan below Pro', function (): void {
        Bus::fake();
        planTier('starter');

        $video = testModeProduction()->start(testModeRevision(), testMode: true);

        expect($video->test_mode)->toBeTrue()
            ->and(testModeProduction()->testModeOffered())->toBeTrue()
            ->and(PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Music)->exists())->toBeTrue();
    });

    it('asks ElevenLabs for pcm_24000 and stores 24 kHz audio, with the cost recorded as usual', function (): void {
        Bus::fake();
        planTier('free');
        $video = testModeProduction()->start(testModeRevision(), testMode: true);
        $step = PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Audio)->where('scene_key', 's001')->sole();

        app(SceneAudioGenerator::class)->generate($step);

        $request = AudioFakes::ttsRequests()[0];
        $audio = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Audio)->where('scene_key', 's001')->sole();
        $wav = (string) Storage::disk('local')->get($audio->path);
        expect($request->url())->toContain('output_format=pcm_24000')
            ->and($audio->meta['sample_rate'])->toBe(24_000)
            ->and(unpack('V', substr($wav, 24, 4))[1])->toBe(24_000)
            // 22 050 samples at 24 kHz.
            ->and($audio->meta['duration_ms'])->toBe(919)
            ->and($video->costLedger()->count())->toBe(1);
    });

    it('never reuses production audio in a test video, nor the reverse', function (): void {
        Bus::fake();
        planTier('pro');
        $revision = testModeRevision();
        $production = testModeProduction()->start($revision);
        foreach (PipelineStep::query()->where('video_id', $production->getKey())->where('step', PipelineStepName::Audio)->get() as $step) {
            app(SceneAudioGenerator::class)->generate($step);
        }

        expect(app(AudioProduction::class)->plan($revision, withSubscription: false)->reusedScenes)->toBe(6)
            ->and(app(AudioProduction::class)->plan($revision, withSubscription: false, testMode: true)->reusedScenes)->toBe(0);
    });

    it('puts the output format in the audio hash', function (): void {
        $voice = Voice::factory()->create(['provider_voice_id' => 'voice_real', 'model_id' => 'eleven_multilingual_v2']);
        $production = TtsRequest::forScene($voice, 's001', 'Narration.', null, null, null);
        $test = TtsRequest::forScene($voice, 's001', 'Narration.', null, null, null, sampleRate: 24_000);

        expect($production->sampleRate)->toBe(44_100)
            ->and($test->outputFormat())->toBe('pcm_24000')
            ->and($test->inputHash())->not->toBe($production->inputHash());

        TtsRequest::forScene($voice, 's001', 'Narration.', null, null, null, sampleRate: 12_345);
    })->throws(InvalidArgumentException::class, 'Unsupported PCM sample rate 12345');

    it('shows the «Teste» badge on the list and on the video page', function (): void {
        planTier('pro');
        $test = Video::factory()->producing()->testMode()->create();
        $normal = Video::factory()->producing()->create();

        Livewire::test(ListVideos::class)
            ->assertTableColumnStateSet('test_badge', 'Teste', $test)
            ->assertTableColumnStateNotSet('test_badge', 'Teste', $normal);

        Livewire::test(ViewVideo::class, ['record' => $test->getKey()])
            ->assertSee('Modo teste')
            ->assertSee('não pode ser enviado ao YouTube');
        Livewire::test(ViewVideo::class, ['record' => $normal->getKey()])
            ->assertDontSee('Modo teste');
    });

    it('refuses a test video when the plan produces pcm_44100, creating nothing (L6)', function (): void {
        Bus::fake();
        planTier('pro');

        expect(fn () => testModeProduction()->start(testModeRevision(), testMode: true))
            ->toThrow(ProductionBlocked::class, 'O plano da ElevenLabs («pro») gera áudio em 44,1 kHz: use «Produzir»');
        expect(Video::query()->count())->toBe(0)
            ->and(PipelineStep::query()->count())->toBe(0);
        Bus::assertNothingDispatched();
    });

    it('still allows a test video when the plan cannot be read', function (): void {
        Bus::fake();
        planTier(null);

        expect(testModeProduction()->start(testModeRevision(), testMode: true)->test_mode)->toBeTrue();
    });

    it('creates the thumbnail step of a test video too (decision 99)', function (): void {
        Bus::fake();
        planTier('free');

        $video = testModeProduction()->start(testModeRevision(), testMode: true);

        expect(PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Thumbnail)->whereNull('scene_key')->count())->toBe(1);
        Bus::assertDispatched(GenerateThumbnailArt::class);
    });

    it('lets only production videos be uploaded', function (): void {
        // A chosen thumbnail is required too (decision 99, tested in ThumbnailTest).
        $withThumbnail = ['thumbnail_asset_id' => '019af3c2-0000-7000-8000-000000000001'];

        expect(Video::factory()->make($withThumbnail)->canUpload())->toBeTrue()
            ->and(Video::factory()->testMode()->make($withThumbnail)->canUpload())->toBeFalse()
            ->and(Video::factory()->testMode()->make()->audioSampleRate())->toBe(24_000)
            ->and(Video::factory()->make()->audioSampleRate())->toBe(44_100);
    });

    it('records the request at 24 kHz even when the step is retried', function (): void {
        Bus::fake();
        planTier('free');
        $video = testModeProduction()->start(testModeRevision(), testMode: true);
        AudioFakes::fakeApi(
            tts: fn (Request $request, int $number): mixed => $number === 1 ? Http::response(['detail' => 'busy'], 503) : AudioFakes::ttsSuccess($request, 'req-ok'),
            subscription: fn (): mixed => Http::response([...AudioFakes::subscription(), 'tier' => 'free']),
        );
        $step = PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Audio)->where('scene_key', 's002')->sole();

        try {
            app(SceneAudioGenerator::class)->generate($step);
        } catch (Throwable) {
            $step->refresh()->forceFill(['status' => 'pending', 'started_at' => null])->save();
        }
        app(SceneAudioGenerator::class)->generate($step);

        expect(array_map(fn (Request $request): bool => str_contains($request->url(), 'output_format=pcm_24000'), AudioFakes::ttsRequests()))->toBe([true, true]);
    });
});
