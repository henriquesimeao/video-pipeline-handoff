<?php

declare(strict_types=1);

use App\Domain\Audio\ApprovalNotNeeded;
use App\Domain\Audio\AudioStepMarkers;
use App\Domain\Audio\PauseReason;
use App\Domain\Audio\SceneAudioGenerator;
use App\Domain\Costs\AssetCost;
use App\Domain\Costs\CostMath;
use App\Domain\Music\MusicGenerator;
use App\Domain\Music\MusicProduction;
use App\Domain\Production\ElevenLabsInFlight;
use App\Domain\Production\ProductionDispatchFailed;
use App\Domain\Production\VideoProduction;
use App\Domain\Seo\SeoEditConflict;
use App\Domain\Seo\VideoSeo;
use App\Domain\Visuals\SceneImageMarkers;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoStatus;
use App\Events\VideoAudioCompleted;
use App\Jobs\Audio\GenerateSceneAudio;
use App\Jobs\Music\GenerateMusic;
use App\Jobs\Seo\BuildSeo;
use App\Jobs\Visuals\GenerateSceneImage;
use App\Jobs\Visuals\GenerateThumbnailArt;
use App\Models\Asset;
use App\Models\BudgetApproval;
use App\Models\PipelineStep;
use App\Models\ProviderQuotaApproval;
use App\Models\ScriptRevision;
use App\Models\User;
use App\Models\Video;
use Illuminate\Bus\PendingBatch;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AudioFakes;
use Tests\Support\MusicFakes;
use Tests\Support\UnavailableQueue;
use Tests\Support\VisualFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config()->set('services.elevenlabs.key', 'sk_test_t14d');
    config()->set('services.gemini.key', 'AIza-test-t14d');
    AudioFakes::price();
    MusicFakes::price();
    VisualFakes::price();
    AudioFakes::fakeApi();
});

function t14d(): VideoProduction
{
    return app(VideoProduction::class);
}

/**
 * The contract example on a new channel (multilingual v2: a chain), with s003 `ai_image`, s004 `ai_video` and s005
 * `stock`: three image scenes, and the track.
 *
 * @param  array<string, mixed>  $channel
 */
function t14dRevision(array $channel = []): ScriptRevision
{
    return AudioFakes::revision(channel: $channel, payload: function (array $payload): array {
        foreach ($payload['scenes'] as $index => $scene) {
            $payload['scenes'][$index]['visual'] = match ($scene['scene_id']) {
                's003' => ['type' => 'ai_image', 'prompt' => VisualFakes::AI_IMAGE_PROMPT],
                's004' => ['type' => 'ai_video', 'prompt' => VisualFakes::AI_VIDEO_PROMPT],
                default => $scene['visual'],
            };
        }

        return $payload;
    });
}

function t14dStep(Video $video, PipelineStepName $name, ?string $sceneKey = null): PipelineStep
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('step', $name)->where('scene_key', $sceneKey)->sole();
}

/**
 * @return list<PipelineStep>
 */
function t14dSteps(Video $video, PipelineStepName $name): array
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('step', $name)->get()->all();
}

function t14dMusicLocked(PipelineStep $step): bool
{
    return app(MusicProduction::class)->isQueued($step);
}

/**
 * Starts a video with the bus faked; then the image and music jobs "end" (steps done, markers and lock released)
 * and `$pauses` are applied ([step name, scene key, reason]). The audio steps that get paused lose their queued
 * marker, as their job would. The bus is faked again, so assertions see only what comes next.
 *
 * @param  list<array{0: PipelineStepName, 1: ?string, 2: PauseReason}>  $pauses
 */
function t14dPaused(array $pauses, ?ScriptRevision $revision = null): Video
{
    Bus::fake();
    $video = t14d()->start($revision ?? t14dRevision());

    foreach (PipelineStep::query()->where('video_id', $video->getKey())->get() as $step) {
        SceneImageMarkers::clearQueued((string) $step->getKey());
        (new UniqueLock(app(Repository::class)))->release(new GenerateMusic((string) $step->getKey()));

        if (in_array($step->step, [PipelineStepName::Visual, PipelineStepName::Music, PipelineStepName::Thumbnail], true)) {
            $step->forceFill(['status' => PipelineStepStatus::Done, 'finished_at' => now()])->save();
        }
    }

    foreach ($pauses as [$name, $sceneKey, $reason]) {
        $step = t14dStep($video, $name, $sceneKey);
        $step->forceFill(['status' => PipelineStepStatus::Paused, 'error' => $reason->prefix().' x', 'finished_at' => null])->save();
        app(AudioStepMarkers::class)->release((string) $step->getKey());
    }

    $video->forceFill(['status' => VideoStatus::PausedBudget])->save();
    Bus::fake();

    return $video->refresh();
}

describe('M1 — the queue refuses the jobs at «Produzir»', function (): void {
    it('pushes nothing when the transaction rolls back, on a real after_commit connection', function (): void {
        config()->set('queue.connections.sync-after-commit', ['driver' => 'sync', 'after_commit' => true]);
        config()->set('queue.default', 'sync-after-commit');
        MusicFakes::fakeApi();
        VisualFakes::fakeApi();
        Event::listen('eloquent.creating: '.PipelineStep::class, function (PipelineStep $step): void {
            if ($step->step === PipelineStepName::Visual) {
                throw new RuntimeException('disk full');
            }
        });

        expect(fn () => t14d()->start(t14dRevision()))->toThrow(RuntimeException::class, 'disk full');

        // The music job was dispatched inside the transaction, before the visual step: the rollback dropped it.
        expect(Video::query()->count())->toBe(0)
            ->and(PipelineStep::query()->count())->toBe(0)
            ->and(DB::table('job_batches')->count())->toBe(0)
            ->and(MusicFakes::musicRequests())->toBe([])
            ->and(VisualFakes::requests())->toBe([])
            ->and(AudioFakes::ttsRequests())->toBe([]);
    });

    it('runs the pushes once the transaction commits, on the same connection', function (): void {
        config()->set('queue.connections.sync-after-commit', ['driver' => 'sync', 'after_commit' => true]);
        config()->set('queue.default', 'sync-after-commit');
        Event::fake([VideoAudioCompleted::class]);
        MusicFakes::fakeApi();
        VisualFakes::fakeApi();

        $video = t14d()->start(t14dRevision());

        expect(MusicFakes::musicRequests())->toHaveCount(1)
            // Three scene images and the thumbnail art (decision 99).
            ->and(VisualFakes::requests())->toHaveCount(4)
            ->and(t14dStep($video, PipelineStepName::Music)->status)->toBe(PipelineStepStatus::Done);
    });

    it('marks the refused steps failed, frees their markers and lock, logs it, and «Retomar» queues them', function (): void {
        Log::spy();
        UnavailableQueue::install();

        try {
            t14d()->start(t14dRevision());
            $this->fail('ProductionDispatchFailed expected');
        } catch (ProductionDispatchFailed $failed) {
            $video = $failed->video;
            // Six audio, three images, the track and the thumbnail.
            expect($failed->failedSteps)->toBe(11)
                ->and($failed->getMessage())->toContain('«Retomar»')
                ->and($failed->getMessage())->not->toContain(UnavailableQueue::ERROR)
                ->and($failed->getPrevious()?->getMessage())->toBe(UnavailableQueue::ERROR);
        }

        $paid = [...t14dSteps($video, PipelineStepName::Audio), ...t14dSteps($video, PipelineStepName::Visual), ...t14dSteps($video, PipelineStepName::Music)];
        expect($paid)->toHaveCount(10);
        foreach ($paid as $step) {
            expect($step->status)->toBe(PipelineStepStatus::Failed)
                ->and($step->error)->toBe(VideoProduction::QUEUE_UNAVAILABLE)
                ->and(app(AudioStepMarkers::class)->isQueued((string) $step->getKey()))->toBeFalse()
                ->and(SceneImageMarkers::isQueued((string) $step->getKey()))->toBeFalse();
        }
        expect(t14dMusicLocked(t14dStep($video, PipelineStepName::Music)))->toBeFalse()
            ->and(t14dStep($video, PipelineStepName::Captions)->status)->toBe(PipelineStepStatus::Pending)
            ->and(t14dStep($video, PipelineStepName::Seo)->status)->toBe(PipelineStepStatus::Pending)
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing)
            ->and(t14d()->hasStuckSteps($video))->toBeTrue();
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'fila')
            && $context['video_id'] === $video->getKey()
            && $context['exception'] instanceof RuntimeException)->once();

        // The queue is back.
        Bus::fake();
        $attempt = t14d()->resumeWithoutApproval($video);

        expect($attempt->resumed)->toBeTrue()
            ->and($attempt->queued)->toBe(11)
            ->and(collect($paid)->map(fn (PipelineStep $step): PipelineStepStatus => $step->refresh()->status)->unique()->all())->toBe([PipelineStepStatus::Pending])
            ->and(t14dStep($video, PipelineStepName::Thumbnail)->status)->toBe(PipelineStepStatus::Pending)
            ->and(t14d()->hasStuckSteps($video))->toBeFalse();
        Bus::assertChained(array_fill(0, 6, GenerateSceneAudio::class));
        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->count() === 3);
        Bus::assertDispatched(GenerateMusic::class);
        Bus::assertDispatched(GenerateThumbnailArt::class);
    });

    it('fails only the audio when only the audio push is refused', function (): void {
        UnavailableQueue::install(fn (mixed $job): bool => $job instanceof GenerateSceneAudio);

        try {
            t14d()->start(t14dRevision());
            $this->fail('ProductionDispatchFailed expected');
        } catch (ProductionDispatchFailed $failed) {
            $video = $failed->video;
            expect($failed->failedSteps)->toBe(6);
        }

        foreach (t14dSteps($video, PipelineStepName::Audio) as $step) {
            expect($step->status)->toBe(PipelineStepStatus::Failed)
                ->and(app(AudioStepMarkers::class)->isQueued((string) $step->getKey()))->toBeFalse();
        }
        foreach (t14dSteps($video, PipelineStepName::Visual) as $step) {
            expect($step->status)->toBe(PipelineStepStatus::Pending)
                ->and(SceneImageMarkers::isQueued((string) $step->getKey()))->toBeTrue();
        }
        expect(t14dStep($video, PipelineStepName::Music)->status)->toBe(PipelineStepStatus::Pending)
            ->and(t14dMusicLocked(t14dStep($video, PipelineStepName::Music)))->toBeTrue()
            ->and(app(AudioStepMarkers::class)->chainRunning((string) $video->getKey()))->toBeFalse()
            ->and(collect(UnavailableQueue::$pushed)->map(fn (mixed $job): string => is_object($job) ? $job::class : $job)->countBy()->all())
            ->toEqual([GenerateMusic::class => 1, GenerateSceneImage::class => 3, GenerateThumbnailArt::class => 1]);
    });

    it('marks the thumbnail step failed when the queue refuses its art, and «Retomar» queues it again (T15b)', function (): void {
        UnavailableQueue::install(fn (mixed $job): bool => $job instanceof GenerateThumbnailArt);

        try {
            t14d()->start(t14dRevision());
            $this->fail('ProductionDispatchFailed expected');
        } catch (ProductionDispatchFailed $failed) {
            $video = $failed->video;
        }

        $thumbnail = t14dStep($video, PipelineStepName::Thumbnail);
        expect($thumbnail->status)->toBe(PipelineStepStatus::Failed)
            ->and($thumbnail->error)->toBe(VideoProduction::QUEUE_UNAVAILABLE)
            ->and(SceneImageMarkers::isQueued((string) $thumbnail->getKey()))->toBeFalse()
            ->and(array_map(fn (PipelineStep $step): string => $step->getKey(), t14d()->stuckSteps($video)))->toContain($thumbnail->getKey());

        Bus::fake();
        t14d()->resumeWithoutApproval($video);

        expect($thumbnail->refresh()->status)->toBe(PipelineStepStatus::Pending)
            ->and($thumbnail->error)->toBeNull()
            ->and(SceneImageMarkers::isQueued((string) $thumbnail->getKey()))->toBeTrue();
        Bus::assertDispatched(GenerateThumbnailArt::class, fn (GenerateThumbnailArt $job): bool => $job->stepId === $thumbnail->getKey() && ! $job->force);
    });

    it('rethrows an error raised inside the transaction, with nothing created', function (): void {
        UnavailableQueue::install();
        Event::listen('eloquent.creating: '.PipelineStep::class, function (PipelineStep $step): void {
            if ($step->step === PipelineStepName::Seo) {
                throw new RuntimeException('deadlock');
            }
        });

        expect(fn () => t14d()->start(t14dRevision()))->toThrow(RuntimeException::class, 'deadlock');
        expect(Video::query()->count())->toBe(0);
    });
});

describe('«Retomar» re-queues steps no job will pick up (M1)', function (): void {
    it('queues a pending audio, image and music step whose dispatch was lost', function (): void {
        Bus::fake();
        $video = t14d()->start(t14dRevision());
        $audio = t14dStep($video, PipelineStepName::Audio, 's002');
        $image = t14dStep($video, PipelineStepName::Visual, 's004');
        $music = t14dStep($video, PipelineStepName::Music);
        expect(t14d()->hasStuckSteps($video))->toBeFalse();

        app(AudioStepMarkers::class)->release((string) $audio->getKey());
        SceneImageMarkers::clearQueued((string) $image->getKey());
        app(MusicProduction::class)->releaseQueued($music);
        expect(array_map(fn (PipelineStep $step): string => (string) $step->getKey(), t14d()->stuckSteps($video)))
            ->toEqualCanonicalizing([$audio->getKey(), $image->getKey(), $music->getKey()]);
        Bus::fake();

        $attempt = t14d()->resumeWithoutApproval($video);

        expect($attempt->resumed)->toBeTrue()
            ->and($attempt->queued)->toBe(3)
            ->and(t14d()->hasStuckSteps($video))->toBeFalse();
        // The video's chain is still running: the lost scene goes as a single job.
        Bus::assertDispatched(GenerateSceneAudio::class, fn (GenerateSceneAudio $job): bool => $job->stepId === $audio->getKey());
        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->pluck('stepId')->all() === [$image->getKey()]);
        Bus::assertDispatched(GenerateMusic::class, fn (GenerateMusic $job): bool => $job->stepId === $music->getKey());
    });

    it('queues the stuck steps even while the paused ones still need an approval', function (): void {
        $video = t14dPaused([[PipelineStepName::Visual, 's003', PauseReason::Budget]]);
        t14dStep($video, PipelineStepName::Visual, 's003')->forceFill(['estimated_cost_usd' => '999.0000'])->save();
        $lost = t14dStep($video, PipelineStepName::Visual, 's004');
        $lost->forceFill(['status' => PipelineStepStatus::Pending, 'finished_at' => null])->save();

        $attempt = t14d()->resumeWithoutApproval($video);

        expect($attempt->resumed)->toBeFalse()
            ->and($attempt->queued)->toBe(1)
            ->and($attempt->reasons[0])->toContain('«Aprovar novo teto»')
            ->and($attempt->reasons[1])->toBe('1 etapa(s) parada(s) sem job voltaram para a fila; as pausadas continuam pausadas.')
            ->and(t14dStep($video, PipelineStepName::Visual, 's003')->status)->toBe(PipelineStepStatus::Paused);
        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->pluck('stepId')->all() === [$lost->getKey()]);
    });
});

describe('modal and approvals', function (): void {
    it('shows as total the sum of the estimates of the steps «Produzir» creates', function (): void {
        Bus::fake();
        $revision = t14dRevision();
        $summary = t14d()->plan($revision);

        $video = t14d()->start($revision);

        $estimates = PipelineStep::query()->where('video_id', $video->getKey())->whereNotNull('estimated_cost_usd')
            ->pluck('estimated_cost_usd')->map(fn (mixed $value): string => (string) $value)->all();
        expect($summary->totalEstimateUsd())->not->toBeNull()
            ->and(CostMath::add('0', ...$estimates))->toBe($summary->totalEstimateUsd());
    });

    it('writes one budget approval when the form is submitted twice and only an image or the track is paused', function (PipelineStepName $name, ?string $sceneKey): void {
        $video = t14dPaused([[$name, $sceneKey, PauseReason::Budget]]);
        $limit = t14d()->suggestedLimit($video);
        $user = User::factory()->create();

        t14d()->approveBudget($video, $limit, $user);

        expect(fn () => t14d()->approveBudget($video, $limit, $user))->toThrow(ApprovalNotNeeded::class, 'Já aprovado')
            ->and(BudgetApproval::query()->count())->toBe(1)
            ->and(t14dStep($video, $name, $sceneKey)->status)->toBe(PipelineStepStatus::Pending);
    })->with([
        'image' => [PipelineStepName::Visual, 's003'],
        'track' => [PipelineStepName::Music, null],
    ]);

    it('writes one quota approval when the form is submitted twice and only the track is paused', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 599_000)));
        $video = t14dPaused([[PipelineStepName::Music, null, PauseReason::Quota]]);
        $user = User::factory()->create();
        $shortfall = t14d()->quotaNeed($video)->shortfall();

        t14d()->approveQuota($video, $shortfall, $user);

        expect(fn () => t14d()->approveQuota($video, $shortfall, $user))->toThrow(ApprovalNotNeeded::class, 'Já aprovado')
            ->and(ProviderQuotaApproval::query()->count())->toBe(1)
            ->and(t14dStep($video, PipelineStepName::Music)->status)->toBe(PipelineStepStatus::Pending);
    });

    it('resumes only the approved video, never another paused one', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 599_000)));
        $pauses = [[PipelineStepName::Visual, 's003', PauseReason::Budget], [PipelineStepName::Music, null, PauseReason::Quota]];
        $b = t14dPaused($pauses);
        $a = t14dPaused($pauses);
        $user = User::factory()->create();

        t14d()->approveBudget($a, t14d()->suggestedLimit($a), $user);
        t14d()->approveQuota($a, t14d()->quotaNeed($a)->shortfall(), $user);

        expect(t14dStep($a, PipelineStepName::Visual, 's003')->status)->toBe(PipelineStepStatus::Pending)
            ->and(t14dStep($a, PipelineStepName::Music)->status)->toBe(PipelineStepStatus::Pending)
            ->and(t14dStep($b, PipelineStepName::Visual, 's003')->status)->toBe(PipelineStepStatus::Paused)
            ->and(t14dStep($b, PipelineStepName::Music)->status)->toBe(PipelineStepStatus::Paused)
            ->and($b->refresh()->status)->toBe(VideoStatus::PausedBudget)
            ->and(BudgetApproval::query()->where('video_id', $b->getKey())->exists())->toBeFalse();
        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->pluck('stepId')->all() === [t14dStep($a, PipelineStepName::Visual, 's003')->getKey()]);
        Bus::assertNotDispatched(GenerateMusic::class, fn (GenerateMusic $job): bool => $job->stepId === t14dStep($b, PipelineStepName::Music)->getKey());
    });

    it('resumes with each approval only the steps paused for its own reason (L3)', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 599_000)));
        $video = t14dPaused([
            [PipelineStepName::Audio, 's001', PauseReason::Quota],
            [PipelineStepName::Visual, 's003', PauseReason::Budget],
            [PipelineStepName::Music, null, PauseReason::Quota],
        ]);
        $user = User::factory()->create();

        t14d()->approveBudget($video, t14d()->suggestedLimit($video), $user);

        expect(t14dStep($video, PipelineStepName::Visual, 's003')->status)->toBe(PipelineStepStatus::Pending)
            ->and(t14dStep($video, PipelineStepName::Audio, 's001')->status)->toBe(PipelineStepStatus::Paused)
            ->and(t14dStep($video, PipelineStepName::Music)->status)->toBe(PipelineStepStatus::Paused)
            ->and($video->refresh()->status)->toBe(VideoStatus::PausedBudget);
        Bus::assertNotDispatched(GenerateMusic::class);
        Bus::assertNotDispatched(GenerateSceneAudio::class);

        Bus::fake();
        t14d()->approveQuota($video, t14d()->quotaNeed($video)->shortfall(), $user);

        expect(t14dStep($video, PipelineStepName::Audio, 's001')->status)->toBe(PipelineStepStatus::Pending)
            ->and(t14dStep($video, PipelineStepName::Music)->status)->toBe(PipelineStepStatus::Pending)
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing);
        Bus::assertDispatched(GenerateMusic::class);
        Bus::assertDispatched(GenerateSceneAudio::class, fn (GenerateSceneAudio $job): bool => $job->stepId === t14dStep($video, PipelineStepName::Audio, 's001')->getKey());
        Bus::assertNothingBatched();
    });
});

describe('L2 — MusicProduction::resume', function (): void {
    it('leaves the track paused while a job holds its unique lock, and counts only what it queued', function (): void {
        $video = t14dPaused([[PipelineStepName::Visual, 's003', PauseReason::Budget], [PipelineStepName::Music, null, PauseReason::Budget]]);
        $music = t14dStep($video, PipelineStepName::Music);
        $lock = Cache::lock(UniqueLock::getKey(new GenerateMusic((string) $music->getKey())), 60);
        expect($lock->get())->toBeTrue();

        expect(app(MusicProduction::class)->resume($video))->toBeFalse()
            ->and($music->refresh()->status)->toBe(PipelineStepStatus::Paused);

        $attempt = t14d()->resumeWithoutApproval($video);
        expect($attempt->resumed)->toBeTrue()
            ->and($attempt->queued)->toBe(1)
            ->and($music->refresh()->status)->toBe(PipelineStepStatus::Paused);
        Bus::assertNotDispatched(GenerateMusic::class);

        $lock->release();
        expect(app(MusicProduction::class)->resume($video))->toBeTrue()
            ->and($music->refresh()->status)->toBe(PipelineStepStatus::Pending);
        Bus::assertDispatched(GenerateMusic::class);
    });

    it('queues nothing when the step changed between the read and the flip', function (): void {
        $video = t14dPaused([[PipelineStepName::Music, null, PauseReason::Budget]]);
        $music = t14dStep($video, PipelineStepName::Music);
        $raced = false;
        Event::listen('eloquent.retrieved: '.PipelineStep::class, function (PipelineStep $step) use ($music, &$raced): void {
            if (! $raced && $step->getKey() === $music->getKey()) {
                $raced = true;
                // Another resume took it meanwhile.
                DB::table('pipeline_steps')->where('id', $music->getKey())->update(['status' => PipelineStepStatus::Running->value]);
            }
        });

        expect(app(MusicProduction::class)->resume($video))->toBeFalse()
            ->and($music->refresh()->status)->toBe(PipelineStepStatus::Running);
        Bus::assertNotDispatched(GenerateMusic::class);
    });

    it('resumes only for the reason given', function (): void {
        $video = t14dPaused([[PipelineStepName::Music, null, PauseReason::Budget]]);

        expect(app(MusicProduction::class)->resume($video, PauseReason::Quota))->toBeFalse()
            ->and(app(MusicProduction::class)->resume($video, PauseReason::Budget))->toBeTrue();
    });

    it('never takes the unique lock to check it', function (): void {
        $video = t14dPaused([[PipelineStepName::Music, null, PauseReason::Budget]]);
        $music = t14dStep($video, PipelineStepName::Music);

        expect(app(MusicProduction::class)->isQueued($music))->toBeFalse()
            // Still free: a dispatch right now would not be dropped.
            ->and(Cache::lock(UniqueLock::getKey(new GenerateMusic((string) $music->getKey())), 60)->get())->toBeTrue();
    });
});

describe('ElevenLabsInFlight (stale running steps)', function (): void {
    it('counts neither audio running longer than 270 s nor music running longer than 630 s', function (): void {
        $audioVideo = Video::factory()->producing()->create(['script_revision_id' => AudioFakes::revision()->getKey()]);
        $fresh = PipelineStep::factory()->audio('s001')->running()->create(['video_id' => $audioVideo->getKey(), 'started_at' => now()->subSeconds(260)]);
        PipelineStep::factory()->audio('s002')->running()->create(['video_id' => $audioVideo->getKey(), 'started_at' => now()->subSeconds(271)]);
        $musicFresh = PipelineStep::factory()->step(PipelineStepName::Music)->running()->create(['video_id' => MusicFakes::video()->getKey(), 'started_at' => now()->subSeconds(620)]);
        $musicStale = PipelineStep::factory()->step(PipelineStepName::Music)->running()->create(['video_id' => MusicFakes::video()->getKey(), 'started_at' => now()->subSeconds(631)]);
        Cache::put(MusicGenerator::runningCreditsKey($musicStale), 9_999, 600);

        expect(SceneAudioGenerator::staleRunningSeconds())->toBe(270)
            ->and(GenerateMusic::STALE_RUNNING_SECONDS)->toBe(630)
            ->and(app(ElevenLabsInFlight::class)->audio())->toBe(ElevenLabsInFlight::audioCredits($fresh))
            // No credits kept for the fresh track: its track's credits count.
            ->and(Cache::has(MusicGenerator::runningCreditsKey($musicFresh)))->toBeFalse()
            ->and(app(ElevenLabsInFlight::class)->music())->toBe(MusicFakes::CREDITS);
    });
});

describe('SEO', function (): void {
    it('queues BuildSeo after the commit', function (): void {
        Bus::fake();
        $video = Video::factory()->producing()->create(['script_revision_id' => AudioFakes::revision()->getKey()]);

        VideoAudioCompleted::dispatch($video);

        Bus::assertDispatched(BuildSeo::class, fn (BuildSeo $job): bool => $job->afterCommit === true);
    });

    it('refuses an edit made from a form filled before the chapters changed (L5)', function (): void {
        $video = Video::factory()->producing()->create(['script_revision_id' => AudioFakes::revision()->getKey(), 'seo' => [
            'title' => 'Old', 'description' => "Intro\n\n0:00 A\n0:20 B\n0:40 C", 'tags' => [],
            VideoSeo::CHAPTERS_BLOCK => "0:00 A\n0:20 B\n0:40 C", VideoSeo::WARNINGS => [],
        ]]);
        $hash = VideoSeo::chaptersHash($video->seo);
        $video->forceFill(['seo' => [...$video->seo, VideoSeo::CHAPTERS_BLOCK => "0:00 A\n0:30 B\n0:50 C"]])->save();

        expect(fn () => app(VideoSeo::class)->edit($video, 'New', 'x', [], $hash))->toThrow(SeoEditConflict::class, 'reabra o formulário')
            ->and($video->refresh()->seo['title'])->toBe('Old');

        app(VideoSeo::class)->edit($video, 'New', 'x', [], VideoSeo::chaptersHash($video->seo));
        expect($video->refresh()->seo['title'])->toBe('New');

        // Without a fingerprint (code callers), no check.
        app(VideoSeo::class)->edit($video, 'Newer', 'x', []);
        expect($video->refresh()->seo['title'])->toBe('Newer');
    });
});

describe('AssetCost::ledgerIds (L7)', function (): void {
    it('reads the ledger ids of audio, images (both shapes) and music', function (AssetType $type, array $meta, array $expected): void {
        $asset = (new Asset)->forceFill(['type' => $type, 'meta' => $meta]);

        expect(AssetCost::ledgerIds($asset))->toBe($expected);
    })->with([
        'audio' => [AssetType::Audio, ['cost_ledger_id' => 'l-1', 'duration_ms' => 500], ['l-1']],
        'reused audio' => [AssetType::Audio, ['cost_ledger_id' => null, 'reused_from_asset_id' => 'a-1'], []],
        'image' => [AssetType::Visual, ['cost_ledger_ids' => ['l-1', 'l-2', 'l-3']], ['l-1', 'l-2', 'l-3']],
        'image before decision 88' => [AssetType::Visual, ['cost_ledger_id' => 'l-9'], ['l-9']],
        'music' => [AssetType::Music, ['ledger_id' => 'l-5', 'length_ms' => 150_000], ['l-5']],
        'no cost' => [AssetType::Caption, ['format' => 'srt'], []],
        'junk' => [AssetType::Visual, ['cost_ledger_ids' => [null, '', 7, 'l-1', 'l-1']], ['l-1']],
    ]);
});
