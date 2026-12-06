<?php

declare(strict_types=1);

use App\Domain\Audio\AudioProduction;
use App\Domain\Audio\PauseReason;
use App\Domain\Audio\ProductionBlocked;
use App\Domain\Audio\SceneAudioGenerator;
use App\Domain\Costs\CostMath;
use App\Domain\Music\MusicGenerator;
use App\Domain\Music\MusicProduction;
use App\Domain\Production\ElevenLabsInFlight;
use App\Domain\Production\VideoProduction;
use App\Domain\Thumbnails\ThumbnailProduction;
use App\Domain\Visuals\SceneImageMarkers;
use App\Domain\Visuals\ScenePlan as ImagePlan;
use App\Domain\Visuals\VisualProduction;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoKind;
use App\Enums\VideoStatus;
use App\Events\VideoAudioCompleted;
use App\Filament\Resources\Scripts\Actions\ProduceAction;
use App\Jobs\Audio\GenerateSceneAudio;
use App\Jobs\Captions\BuildCaptions;
use App\Jobs\Music\GenerateMusic;
use App\Jobs\Seo\BuildSeo;
use App\Jobs\Visuals\GenerateSceneImage;
use App\Jobs\Visuals\GenerateThumbnailArt;
use App\Models\Asset;
use App\Models\BudgetApproval;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\ProviderQuotaApproval;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\User;
use App\Models\Video;
use Illuminate\Bus\PendingBatch;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AudioFakes;
use Tests\Support\MusicFakes;
use Tests\Support\VisualFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config()->set('services.elevenlabs.key', 'sk_test_t14b');
    config()->set('services.gemini.key', 'AIza-test-t14b');
    AudioFakes::price();
    MusicFakes::price();
    VisualFakes::price();
    AudioFakes::fakeApi();
});

function t14b(): VideoProduction
{
    return app(VideoProduction::class);
}

/**
 * The contract example on a new channel (real voice, multilingual v2: a chain), with s003 as `ai_image` and s004 as
 * `ai_video` (s005 is `stock` in the example): three image scenes. `$withMusic` false drops `music`.
 *
 * @param  array<string, mixed>  $channel
 */
function t14bRevision(bool $withMusic = true, array $channel = [], bool $images = true): ScriptRevision
{
    return AudioFakes::revision(channel: $channel, payload: function (array $payload) use ($withMusic, $images): array {
        foreach ($payload['scenes'] as $index => $scene) {
            $payload['scenes'][$index]['visual'] = match (true) {
                // Diagram scenes get an illustration too (decision 89).
                ! $images && (in_array($scene['visual']['type'], ['ai_image', 'ai_video', 'stock'], true)
                    || ($scene['visual']['template'] ?? null) === 'labeled_diagram') => ['type' => 'character'],
                ! $images => $scene['visual'],
                $scene['scene_id'] === 's003' => ['type' => 'ai_image', 'prompt' => VisualFakes::AI_IMAGE_PROMPT],
                $scene['scene_id'] === 's004' => ['type' => 'ai_video', 'prompt' => VisualFakes::AI_VIDEO_PROMPT],
                default => $scene['visual'],
            };
        }

        if (! $withMusic) {
            unset($payload['music']);
        }

        return $payload;
    });
}

function t14bStep(Video $video, PipelineStepName $name, ?string $sceneKey = null): PipelineStep
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('step', $name)->where('scene_key', $sceneKey)->sole();
}

/**
 * As the image and music workers do when their jobs end: the steps are done, the queued markers and the music unique
 * lock released. The audio jobs are still queued (their markers stay).
 */
function t14bJobsEnded(Video $video): void
{
    foreach (PipelineStep::query()->where('video_id', $video->getKey())->get() as $step) {
        SceneImageMarkers::clearQueued((string) $step->getKey());
        (new UniqueLock(app(Repository::class)))->release(new GenerateMusic((string) $step->getKey()));

        if (in_array($step->step, [PipelineStepName::Visual, PipelineStepName::Music, PipelineStepName::Thumbnail], true) && $step->status === PipelineStepStatus::Pending) {
            $step->forceFill(['status' => PipelineStepStatus::Done, 'finished_at' => now()])->save();
        }
    }
}

/**
 * A started video whose image s003 is paused by the budget and whose track is paused for `$musicReason` (the audio
 * stays pending). The bus is faked again, so the assertions see only what resuming dispatches.
 */
function t14bPausedVideo(PauseReason $musicReason = PauseReason::Budget): Video
{
    Bus::fake();
    $video = t14b()->start(t14bRevision());
    t14bJobsEnded($video);

    t14bStep($video, PipelineStepName::Visual, 's003')
        ->forceFill(['status' => PipelineStepStatus::Paused, 'error' => PauseReason::Budget->prefix().' x'])->save();
    t14bStep($video, PipelineStepName::Music)
        ->forceFill(['status' => PipelineStepStatus::Paused, 'error' => $musicReason->prefix().' x'])->save();
    $video->forceFill(['status' => VideoStatus::PausedBudget])->save();

    Bus::fake();

    return $video->refresh();
}

describe('«Produzir» starts every part', function (): void {
    it('creates the video with audio, captions, seo, music and visual steps and dispatches them', function (): void {
        Bus::fake();
        $revision = t14bRevision();

        $video = t14b()->start($revision);

        $steps = PipelineStep::query()->where('video_id', $video->getKey())->get();
        expect($video->status)->toBe(VideoStatus::Producing)
            ->and($video->kind)->toBe(VideoKind::Long)
            ->and($steps->where('step', PipelineStepName::Audio)->pluck('scene_key')->sort()->values()->all())->toBe(AudioFakes::EXAMPLE_SCENES)
            ->and($steps->where('step', PipelineStepName::Visual)->pluck('scene_key')->sort()->values()->all())->toBe(VisualFakes::IMAGE_SCENES)
            ->and($steps->where('step', PipelineStepName::Captions))->toHaveCount(1)
            ->and($steps->where('step', PipelineStepName::Seo))->toHaveCount(1)
            ->and($steps->where('step', PipelineStepName::Music))->toHaveCount(1)
            ->and($steps->pluck('status')->unique()->all())->toBe([PipelineStepStatus::Pending])
            ->and(t14bStep($video, PipelineStepName::Music)->estimated_cost_usd)->toBe(MusicFakes::COST)
            ->and(t14bStep($video, PipelineStepName::Seo)->estimated_cost_usd)->toBeNull();

        Bus::assertChained(array_fill(0, 6, GenerateSceneAudio::class));
        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->count() === 3
            && $batch->jobs->every(fn (object $job): bool => $job instanceof GenerateSceneImage));
        Bus::assertDispatched(GenerateMusic::class, fn (GenerateMusic $job): bool => $job->stepId === t14bStep($video, PipelineStepName::Music)->getKey());
    });

    it('creates no music step for a script without «music» (decision 83)', function (): void {
        Bus::fake();

        $video = t14b()->start(t14bRevision(withMusic: false));

        expect(PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Music)->exists())->toBeFalse()
            ->and(t14b()->plan(t14bRevision(withMusic: false))->music)->toBeNull();
        Bus::assertNotDispatched(GenerateMusic::class);
    });

    it('is blocked without GEMINI_API_KEY when an image must be generated, and creates nothing', function (): void {
        Bus::fake();
        config()->set('services.gemini.key', '');
        $revision = t14bRevision();

        expect(t14b()->blockers($revision))->toContain('GEMINI_API_KEY não está configurada no .env.')
            ->and(fn () => t14b()->start($revision))->toThrow(ProductionBlocked::class, 'GEMINI_API_KEY');

        expect(Video::query()->count())->toBe(0)
            ->and(PipelineStep::query()->count())->toBe(0);
        Bus::assertNothingDispatched();
        Bus::assertNothingBatched();
    });

    it('needs GEMINI_API_KEY for the thumbnail art even when no scene needs an image, unless the art is reused', function (): void {
        config()->set('services.gemini.key', '');
        $revision = t14bRevision(images: false);

        expect(t14b()->blockers($revision))->toBe(['GEMINI_API_KEY não está configurada no .env (arte da thumbnail).']);

        // An art of the same channel and prompt is on disk (decision 99: reused like a scene image).
        $video = Video::factory()->producing()->create(['script_revision_id' => $revision->getKey()]);
        $hash = app(ThumbnailProduction::class)->plan($video)->inputHash;
        Storage::disk('local')->put('thumbnails/x/art/a.jpg', VisualFakes::jpeg(32, 18));
        Asset::query()->create([
            'video_id' => $video->getKey(), 'type' => AssetType::Thumbnail, 'scene_key' => null, 'disk' => 'local',
            'path' => 'thumbnails/x/art/a.jpg', 'meta' => ['kind' => 'art'], 'checksum' => 'x', 'input_hash' => $hash,
        ]);

        expect(t14b()->blockers($revision))->toBe([]);
    });

    it('creates no thumbnail step, estimate or Gemini blocker for a Short (decision 101), which uploads without one', function (): void {
        Bus::fake();
        config()->set('services.gemini.key', '');
        $revision = t14bRevision(images: false);
        Script::query()->whereKey($revision->script_id)->firstOrFail()->forceFill(['format' => 'short'])->save();

        $summary = t14b()->plan($revision);

        expect(t14b()->blockers($revision))->toBe([])
            ->and($summary->thumbnail)->toBeNull()
            ->and($summary->imageCount())->toBe(0)
            ->and((string) ProduceAction::summary($summary))->toContain('sem thumbnail (Shorts, decisão 101)');

        $video = t14b()->start($revision);

        expect($video->kind)->toBe(VideoKind::Short)
            ->and(PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Thumbnail)->exists())->toBeFalse()
            ->and($video->canUpload())->toBeTrue()
            ->and(fn () => app(ThumbnailProduction::class)->start($video))->toThrow(InvalidArgumentException::class, 'decision 101');
        Bus::assertNotDispatched(GenerateThumbnailArt::class);

        // A long video still needs a chosen thumbnail.
        $long = Video::factory()->producing()->create(['script_revision_id' => t14bRevision()->getKey()]);
        expect($long->canUpload())->toBeFalse();
    });

    it('is blocked, with the reason, when the video\'s Short is not in the revision', function (): void {
        $revision = t14bRevision();
        $draft = t14b()->draft($revision)->forceFill(['kind' => VideoKind::Short, 'short_key' => 'sh99']);

        expect(t14b()->blockers($revision, $draft))->toContain('O Short «sh99» não existe em shorts[] da revisão deste vídeo: não há como saber quais cenas ele usa.')
            ->and(t14b()->plan($revision, $draft)->images)->toBeNull()
            ->and(t14b()->plan($revision, $draft)->imagesProblem)->toContain('sh99');
    });

    it('rolls everything back when a step cannot be created', function (): void {
        Bus::fake();
        Event::listen('eloquent.creating: '.PipelineStep::class, function (PipelineStep $step): void {
            if ($step->step === PipelineStepName::Visual) {
                throw new RuntimeException('disk full');
            }
        });

        expect(fn () => t14b()->start(t14bRevision()))->toThrow(RuntimeException::class, 'disk full');

        expect(Video::query()->count())->toBe(0)
            ->and(PipelineStep::query()->count())->toBe(0);
        // The audio is dispatched only after the commit.
        Bus::assertNotDispatched(GenerateSceneAudio::class);
        Bus::assertNothingBatched();
    });

    it('pushes queued jobs only after the transaction commits', function (): void {
        expect(config('queue.connections.redis.after_commit'))->toBeTrue()
            ->and(config('queue.connections.redis-long.after_commit'))->toBeTrue();
    });

    it('sums the parts of the plan against the channel budget', function (): void {
        $revision = t14bRevision();

        $summary = t14b()->plan($revision);
        $images = app(VisualProduction::class)->plan(t14b()->draft($revision));
        // The thumbnail art counts as one more image (decision 99).
        $thumbnail = app(ThumbnailProduction::class)->plan(t14b()->draft($revision));
        $imagesTotal = CostMath::add('0', ...array_map(fn (ImagePlan $plan): string => (string) $plan->estimatedCostUsd, [...$images, $thumbnail]));

        expect($summary->imageCount())->toBe(4)
            ->and($summary->sceneImageCount())->toBe(3)
            ->and($summary->thumbnail?->reused)->toBeFalse()
            ->and($summary->imagesEstimateUsd())->toBe($imagesTotal)
            ->and($summary->music?->credits)->toBe(MusicFakes::CREDITS)
            ->and($summary->musicEstimateUsd())->toBe(MusicFakes::COST)
            ->and($summary->totalEstimateUsd())->toBe(CostMath::add((string) $summary->audio->estimatedCostUsd, $imagesTotal, MusicFakes::COST))
            ->and($summary->credits())->toBe($summary->audio->credits + MusicFakes::CREDITS)
            ->and($summary->overBudget())->toBeFalse();

        $small = t14b()->plan(t14bRevision(channel: ['budget_long_usd' => '0.10']));
        expect($small->overBudget())->toBeTrue();
    });

    it('plans a reused track at no cost and no credits', function (): void {
        $revision = t14bRevision();
        MusicFakes::fakeApi();
        // Runs on the sync queue: the track of the first video is generated and stored now.
        app(MusicProduction::class)->start(MusicFakes::video($revision));
        expect(Asset::query()->where('type', AssetType::Music)->count())->toBe(1);

        $summary = t14b()->plan(MusicFakes::nextRevision($revision));

        expect($summary->music?->reused)->toBeTrue()
            ->and($summary->music?->credits)->toBe(0)
            ->and($summary->musicEstimateUsd())->toBe('0.0000')
            ->and($summary->musicCredits())->toBe(0);
    });
});

describe('ElevenLabs quota shared by speech and music (decision 80)', function (): void {
    it('counts running audio and running music in flight', function (): void {
        $audioVideo = Video::factory()->producing()->create(['script_revision_id' => AudioFakes::revision()->getKey()]);
        $audio = PipelineStep::factory()->audio('s001')->running()->create(['video_id' => $audioVideo->getKey()]);
        $music = PipelineStep::factory()->step(PipelineStepName::Music)->running()->create(['video_id' => MusicFakes::video()->getKey()]);
        Cache::put(MusicGenerator::runningCreditsKey($music), 2_250, 600);
        $scene = ElevenLabsInFlight::audioCredits($audio);

        expect($scene)->toBeGreaterThan(0)
            ->and(app(ElevenLabsInFlight::class)->audio())->toBe($scene)
            ->and(app(ElevenLabsInFlight::class)->music())->toBe(2_250)
            ->and(app(ElevenLabsInFlight::class)->total())->toBe($scene + 2_250)
            ->and(app(ElevenLabsInFlight::class)->total($music))->toBe($scene)
            ->and(app(SceneAudioGenerator::class)->runningCredits())->toBe($scene)
            ->and(app(MusicGenerator::class)->runningCredits())->toBe(2_250);
    });

    it('pauses a scene when a running music track takes the credits it needs', function (): void {
        $music = PipelineStep::factory()->step(PipelineStepName::Music)->running()->create(['video_id' => MusicFakes::video()->getKey()]);
        Cache::put(MusicGenerator::runningCreditsKey($music), 2_250, 600);
        // 2 260 credits left: enough for one scene alone, not for the scene plus the track in flight.
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 600_000 - 2_260)));
        Bus::fake();
        $video = app(AudioProduction::class)->start(AudioFakes::revision());
        $step = t14bStep($video, PipelineStepName::Audio, 's001');

        app(SceneAudioGenerator::class)->generate($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Paused)
            ->and(PauseReason::of($step->error))->toBe(PauseReason::Quota)
            ->and($step->error)->toContain('em geração agora 2.250')
            ->and(AudioFakes::ttsRequests())->toBe([]);

        // Once the track is done, the same scene fits.
        $music->forceFill(['status' => PipelineStepStatus::Done])->save();
        $step->forceFill(['status' => PipelineStepStatus::Pending, 'error' => null])->save();
        app(SceneAudioGenerator::class)->generate($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done);
    });

    it('pauses the track when running scenes take the credits it needs', function (): void {
        $audioVideo = Video::factory()->producing()->create(['script_revision_id' => AudioFakes::revision()->getKey()]);
        $running = PipelineStep::factory()->audio('s001')->running()->create(['video_id' => $audioVideo->getKey()]);
        $scene = ElevenLabsInFlight::audioCredits($running);
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 600_000 - MusicFakes::CREDITS - $scene + 1)));
        MusicFakes::fakeApi();
        Bus::fake();
        $step = app(MusicProduction::class)->start(MusicFakes::video());

        app(MusicGenerator::class)->generate($step ?? throw new RuntimeException('no music step'));

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Paused)
            ->and(PauseReason::of($step->error))->toBe(PauseReason::Quota)
            ->and(MusicFakes::musicRequests())->toBe([]);

        // Once the scene is done, the same track fits.
        $running->forceFill(['status' => PipelineStepStatus::Done])->save();
        $step->forceFill(['status' => PipelineStepStatus::Pending, 'error' => null])->save();
        app(MusicGenerator::class)->generate($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(MusicFakes::musicRequests())->toHaveCount(1);
    });

    it('reads the subscription for the music gate with the short job timeout, under the audio lock settings', function (): void {
        $timeouts = [];
        AudioFakes::fakeApi(subscription: function (Request $request, array $options) use (&$timeouts): mixed {
            $timeouts[] = $options['timeout'] ?? null;

            return Http::response(AudioFakes::subscription());
        });
        MusicFakes::fakeApi();
        Bus::fake();
        $step = app(MusicProduction::class)->start(MusicFakes::video());

        app(MusicGenerator::class)->generate($step ?? throw new RuntimeException('no music step'));

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($timeouts)->toBe([10])
            ->and(GenerateMusic::QUOTA_LOCK_WAIT_SECONDS)->toBe(SceneAudioGenerator::QUOTA_LOCK_WAIT_SECONDS)
            ->and(GenerateMusic::QUOTA_LOCK_WAIT_SECONDS + 10 + (int) config('pipeline.music.timeout'))->toBeLessThan((new GenerateMusic('x'))->timeout);
    });

    it('gives the audio supervisor the timeout of the audio job (T09b budget)', function (): void {
        $job = new GenerateSceneAudio('x');

        expect(config('horizon.defaults.supervisor-audio.timeout'))->toBe($job->timeout)
            ->and($job->timeout)->toBeLessThan(config('queue.connections.redis.retry_after'));
    });

    it('counts paused music in the credits a video needs', function (): void {
        Bus::fake();
        $video = t14b()->start(t14bRevision());
        $music = t14bStep($video, PipelineStepName::Music);
        $music->forceFill(['status' => PipelineStepStatus::Paused, 'error' => PauseReason::Quota->prefix().' x'])->save();

        expect(t14b()->isPausedFor($video, PauseReason::Quota))->toBeTrue()
            ->and(t14b()->quotaNeed($video)->credits)->toBe(MusicFakes::CREDITS);
    });
});

describe('approvals and «Retomar» for every step type', function (): void {
    it('shows the pause of an image or the track', function (): void {
        $video = t14bPausedVideo();

        expect(t14b()->isPaused($video))->toBeTrue()
            ->and(t14b()->isPausedFor($video, PauseReason::Budget))->toBeTrue()
            ->and(t14b()->isPausedFor($video, PauseReason::Quota))->toBeFalse()
            ->and(array_map(fn (PipelineStep $step): string => $step->step->value, t14b()->pausedSteps($video)))->toBe(['visual', 'music']);
    });

    it('«Aprovar novo teto» resumes the paused image and track', function (): void {
        $video = t14bPausedVideo();

        $approval = t14b()->approveBudget($video, t14b()->suggestedLimit($video), User::factory()->create());

        expect($approval->pipeline_step_id)->toBe(t14bStep($video, PipelineStepName::Visual, 's003')->getKey())
            ->and(t14bStep($video, PipelineStepName::Visual, 's003')->status)->toBe(PipelineStepStatus::Pending)
            ->and(t14bStep($video, PipelineStepName::Music)->status)->toBe(PipelineStepStatus::Pending)
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing)
            ->and(BudgetApproval::query()->count())->toBe(1);
        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->pluck('stepId')->all() === [t14bStep($video, PipelineStepName::Visual, 's003')->getKey()]);
        Bus::assertDispatched(GenerateMusic::class);
    });

    it('«Retomar» resumes a paused image without asking ElevenLabs when the budget covers it', function (): void {
        $video = t14bPausedVideo();
        t14bStep($video, PipelineStepName::Music)->forceFill(['status' => PipelineStepStatus::Done, 'error' => null])->save();
        $before = count(AudioFakes::subscriptionRequests());

        $attempt = t14b()->resumeWithoutApproval($video);

        expect($attempt->resumed)->toBeTrue()
            ->and($attempt->queued)->toBe(1)
            ->and(t14bStep($video, PipelineStepName::Visual, 's003')->status)->toBe(PipelineStepStatus::Pending)
            ->and(count(AudioFakes::subscriptionRequests()))->toBe($before)
            ->and(BudgetApproval::query()->count())->toBe(0);
    });

    it('«Retomar» refuses while the budget does not cover the paused image', function (): void {
        $video = t14bPausedVideo();
        t14bStep($video, PipelineStepName::Visual, 's003')->forceFill(['estimated_cost_usd' => '999.0000'])->save();

        $attempt = t14b()->resumeWithoutApproval($video);

        expect($attempt->resumed)->toBeFalse()
            ->and($attempt->reasons[0])->toContain('«Aprovar novo teto»')
            ->and(t14bStep($video, PipelineStepName::Visual, 's003')->status)->toBe(PipelineStepStatus::Paused);
    });

    it('«Liberar créditos extras» resumes a track paused by the quota', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 599_000)));
        $video = t14bPausedVideo(PauseReason::Quota);
        $need = t14b()->quotaNeed($video);

        expect($need->credits)->toBe(MusicFakes::CREDITS)
            ->and($need->shortfall())->toBe(MusicFakes::CREDITS - 1_000);

        t14b()->approveQuota($video, $need->shortfall(), User::factory()->create());

        expect(ProviderQuotaApproval::query()->sole()->extra_units)->toBe(MusicFakes::CREDITS - 1_000)
            ->and(t14bStep($video, PipelineStepName::Music)->status)->toBe(PipelineStepStatus::Pending)
            // Only the steps paused for the quota resume (T14d L3): the image paused by the budget waits for its approval.
            ->and(t14bStep($video, PipelineStepName::Visual, 's003')->status)->toBe(PipelineStepStatus::Paused)
            ->and($video->refresh()->status)->toBe(VideoStatus::PausedBudget);
        Bus::assertDispatched(GenerateMusic::class);
        Bus::assertNothingBatched();
    });
});

describe('cost already recorded = the asset\'s own ledger row (review T12 M3)', function (): void {
    it('records the cost of a scene whose asset points to another step\'s ledger row, without calling again', function (): void {
        $video = app(AudioProduction::class)->start(AudioFakes::revision());
        $step = t14bStep($video, PipelineStepName::Audio, 's002');
        $audio = Asset::query()->where('pipeline_step_id', $step->getKey())->where('type', AssetType::Audio)->sole();
        $foreign = CostLedger::query()->where('pipeline_step_id', t14bStep($video, PipelineStepName::Audio, 's003')->getKey())->sole();
        $audio->forceFill(['meta' => [...$audio->meta, 'cost_ledger_id' => $foreign->getKey()]])->save();
        $step->forceFill(['status' => PipelineStepStatus::Failed, 'error' => 'x'])->save();
        $requests = count(AudioFakes::ttsRequests());
        $rows = CostLedger::query()->where('pipeline_step_id', $step->getKey())->count();

        app(SceneAudioGenerator::class)->generate($step);

        $own = $audio->refresh()->meta['cost_ledger_id'];
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(count(AudioFakes::ttsRequests()))->toBe($requests)
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe($rows + 1)
            ->and($own)->not->toBe($foreign->getKey())
            ->and(CostLedger::query()->whereKey($own)->value('pipeline_step_id'))->toBe($step->getKey());
    });

    it('records nothing when the asset\'s own ledger row exists', function (): void {
        $video = app(AudioProduction::class)->start(AudioFakes::revision());
        $step = t14bStep($video, PipelineStepName::Audio, 's002');
        $step->forceFill(['status' => PipelineStepStatus::Failed, 'error' => 'x'])->save();
        $rows = CostLedger::query()->count();

        app(SceneAudioGenerator::class)->generate($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(CostLedger::query()->count())->toBe($rows);
    });
});

describe('SEO after the audio (decision 69)', function (): void {
    it('queues BuildSeo next to the captions when the audio is complete', function (): void {
        Bus::fake();
        $video = Video::factory()->producing()->create(['script_revision_id' => AudioFakes::revision()->getKey()]);

        VideoAudioCompleted::dispatch($video);

        Bus::assertDispatched(BuildSeo::class, fn (BuildSeo $job): bool => $job->videoId === $video->getKey());
        Bus::assertDispatched(BuildCaptions::class);
    });
});
