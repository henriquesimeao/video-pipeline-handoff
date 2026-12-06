<?php

declare(strict_types=1);

use App\Domain\Audio\AudioStepMarkers;
use App\Domain\Characters\CharacterClips;
use App\Domain\Characters\CharacterImages;
use App\Domain\Production\ProductionDispatchFailed;
use App\Domain\Production\VideoProduction;
use App\Domain\Render\RenderActivity;
use App\Domain\Render\RenderInProgress;
use App\Domain\Visuals\CharacterChoice;
use App\Domain\Visuals\CharacterClipChooser;
use App\Domain\Visuals\CharacterPromptBuilder;
use App\Domain\Visuals\CharacterScene;
use App\Domain\Visuals\CharacterVisuals;
use App\Domain\Visuals\ReferenceImageFitter;
use App\Domain\Visuals\SceneImageGenerator;
use App\Domain\Visuals\SceneImageMarkers;
use App\Domain\Visuals\VisualProduction;
use App\Domain\Visuals\VisualScript;
use App\Enums\AssetType;
use App\Enums\CharacterImageRole;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoKind;
use App\Events\VideoAudioCompleted;
use App\Filament\Resources\Characters\Pages\EditCharacter;
use App\Filament\Resources\Characters\RelationManagers\ClipsRelationManager;
use App\Filament\Resources\Videos\Pages\ViewVideo;
use App\Filament\Resources\Videos\RelationManagers\StepsRelationManager;
use App\Http\Controllers\AssetMediaController;
use App\Jobs\Visuals\GenerateSceneImage;
use App\Models\Asset;
use App\Models\Channel;
use App\Models\Character;
use App\Models\CharacterClip;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\User;
use App\Models\Video;
use Filament\Actions\Testing\TestAction;
use Illuminate\Bus\PendingBatch;
use Illuminate\Bus\UniqueLock;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\AudioFakes;
use Tests\Support\CharacterFixtures;
use Tests\Support\ClipFakes;
use Tests\Support\MusicFakes;
use Tests\Support\RenderFakes;
use Tests\Support\UnavailableQueue;
use Tests\Support\VisualFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config()->set('services.gemini.key', 'AIza-test-characters-fixes');
    VisualFakes::prices();
    RenderFakes::configure();
});

function t18fVisuals(): VisualProduction
{
    return app(VisualProduction::class);
}

function t18fReady(): Character
{
    return CharacterFixtures::readyReferenceCharacter(['name' => 'Professor Cogwick']);
}

/**
 * @param  (Closure(array<string, mixed>): array<string, mixed>)|null  $payload
 * @param  array<string, mixed>  $channel
 */
function t18fVideo(?Character $character, bool $audio = true, array $channel = [], ?Closure $payload = null): Video
{
    $video = VisualFakes::video(ClipFakes::revision($character, $channel, $payload));

    if ($audio) {
        ClipFakes::audio($video);
    }

    return $video;
}

function t18fStep(Video $video, string $sceneId): PipelineStep
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Visual)->where('scene_key', $sceneId)->sole();
}

function t18fRun(PipelineStep $step, bool $force = false): void
{
    $job = (new GenerateSceneImage((string) $step->getKey(), $force))->withFakeQueueInteractions();
    $job->handle(app(SceneImageGenerator::class));
}

/**
 * @return list<Request> the Gemini requests that carry reference images
 */
function t18fCharacterRequests(): array
{
    return array_values(array_filter(VisualFakes::requests(), static fn (Request $request): bool => is_array($request['input'])));
}

/**
 * Sets the real duration of a scene's audio (ms), as «Refazer áudio» would leave it.
 */
function t18fAudioDuration(Video $video, string $sceneId, int $durationMs): void
{
    Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Audio)->where('scene_key', $sceneId)->each(
        fn (Asset $asset): bool => $asset->forceFill(['meta' => [...$asset->meta, 'duration_ms' => $durationMs]])->save(),
    );
}

function t18fRenderUnderway(Video $video): void
{
    $step = PipelineStep::query()->create([
        'video_id' => $video->getKey(),
        'step' => PipelineStepName::Render,
        'scene_key' => 's001',
        'status' => PipelineStepStatus::Pending,
        'attempts' => 0,
    ]);

    expect(Cache::lock(UniqueLock::getKey(RenderActivity::job($step)), 60)->get())->toBeTrue();
}

/**
 * @param  array<string, array{int, list<string>}>  $scenes  scene id → [index, codes]
 * @return list<CharacterScene>
 */
function t18fScenes(array $scenes): array
{
    $character = Character::factory()->reference()->make(['name' => 'X']);
    $channel = Channel::factory()->make();
    $channel->forceFill(['id' => '019af3c2-7b1c-7d2e-8f3a-5c6d7e8f9a0b']);
    $list = [];

    foreach ($scenes as $sceneId => [$index, $codes]) {
        $scene = CharacterPromptBuilder::for(['scene_id' => $sceneId, 'visual' => ['type' => 'character']], $index, $character, $channel);
        $list[] = new CharacterScene($sceneId, $index, $codes, $scene->prompt);
    }

    return $list;
}

function t18fClipRow(string $id, int $durationMs, array $codes = [], int $width = 1280, int $height = 720): CharacterClip
{
    $clip = CharacterClip::factory()->make(['duration_ms' => $durationMs, 'frames' => intdiv($durationMs * 24, 1000), 'codes' => $codes, 'width' => $width, 'height' => $height, 'sha256' => hash('sha256', $id)]);
    $clip->forceFill(['id' => $id]);

    return $clip;
}

/**
 * @param  array<string, CharacterChoice>  $choices
 * @return array<string, string|null>
 */
function t18fPicked(array $choices): array
{
    return array_map(fn (CharacterChoice $choice): ?string => $choice->clip?->getKey(), $choices);
}

describe('M1 — a character that is no longer ready', function (): void {
    it('keeps the waiting steps waiting, then ends them with the narrator card instead of the plain image path', function (): void {
        Bus::fake();
        $character = t18fReady();
        $video = t18fVideo($character, audio: false);
        t18fVisuals()->start($video);
        $character->approvedImage(CharacterImageRole::Sheet)?->forceFill(['approved' => false])->save();
        $ids = [(string) t18fStep($video, 's001')->getKey(), (string) t18fStep($video, 's006')->getKey()];
        sort($ids);

        $waiting = t18fVisuals()->stepsWaitingForAudio($video);
        sort($waiting);

        expect($waiting)->toBe($ids)
            ->and(app(VideoProduction::class)->stuckSteps($video))->toBe([]);

        ClipFakes::audio($video);
        event(new VideoAudioCompleted($video));

        Bus::assertBatched(function (PendingBatch $batch) use ($ids): bool {
            $queued = $batch->jobs->pluck('stepId')->all();
            sort($queued);

            return $queued === $ids;
        });

        foreach ($ids as $id) {
            t18fRun(PipelineStep::query()->findOrFail($id));
        }

        foreach (['s001', 's006'] as $sceneId) {
            $step = t18fStep($video, $sceneId);
            expect($step->status)->toBe(PipelineStepStatus::Done)
                ->and($step->error)->toBe(CharacterVisuals::UNAVAILABLE_NOTE)
                ->and(ClipFakes::visualOf($video, $sceneId))->toBeNull();
        }

        expect(t18fCharacterRequests())->toBe([])
            ->and(app(VideoProduction::class)->stuckSteps($video))->toBe([]);
    });

    it('also resolves a failed step «Tentar de novo» when the character was deleted, and removes the old asset', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        expect(ClipFakes::visualOf($video, 's001'))->not->toBeNull();

        $character->delete();
        $step = t18fStep($video, 's001');
        $step->forceFill(['status' => PipelineStepStatus::Failed, 'error' => 'x'])->save();
        Bus::fake();

        expect(t18fVisuals()->retry($step))->toBeTrue();

        t18fRun($step);

        $step->refresh();
        expect($step->status)->toBe(PipelineStepStatus::Done)
            ->and($step->error)->toBe(CharacterVisuals::UNAVAILABLE_NOTE)
            ->and($step->error)->not->toContain('não existe na revisão')
            ->and(ClipFakes::visualOf($video, 's001'))->toBeNull()
            ->and(app(VideoProduction::class)->stuckSteps($video))->toBe([]);
    });
});

describe('M2 — the real audio after the step is done', function (): void {
    it('resets a finished clip whose slot grew and chooses again, leaving images alone', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        $short = ClipFakes::clip($character, ['E1', 'G1'], 2_000, label: 'curto');
        $long = ClipFakes::clip($character, ['E1', 'G1'], 9_000, label: 'longo');
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        $imageAsset = ClipFakes::visualOf($video, 's006');
        $requests = count(VisualFakes::requests());

        expect(ClipFakes::visualOf($video, 's001')?->meta['clip_id'] ?? null)->toBe($short->getKey());

        t18fAudioDuration($video, 's001', 10_000);
        Bus::fake();
        event(new VideoAudioCompleted($video));

        expect(t18fStep($video, 's001')->status)->toBe(PipelineStepStatus::Pending)
            ->and(t18fStep($video, 's001')->estimated_cost_usd)->toBe('0.0000')
            ->and(t18fStep($video, 's006')->status)->toBe(PipelineStepStatus::Done);

        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->pluck('stepId')->all() === [t18fStep($video, 's001')->getKey()]);

        t18fRun(t18fStep($video, 's001'));

        expect(t18fStep($video, 's001')->status)->toBe(PipelineStepStatus::Done)
            ->and(ClipFakes::visualOf($video, 's001')?->meta['clip_id'] ?? null)->toBe($long->getKey())
            ->and(ClipFakes::visualOf($video, 's001')?->meta['slot_ms'] ?? 0)->toBeGreaterThan(9_000)
            ->and(ClipFakes::visualOf($video, 's006')?->getKey())->toBe($imageAsset?->getKey())
            ->and(VisualFakes::requests())->toHaveCount($requests);
    });

    it('moves an automatic image to a clip that fits now, for free; an image with no clip stays', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        $s006 = ClipFakes::visualOf($video, 's006');
        $requests = count(VisualFakes::requests());
        $clip = ClipFakes::clip($character, ['E1', 'G1'], 2_000);

        Bus::fake();
        event(new VideoAudioCompleted($video));

        expect(t18fStep($video, 's001')->status)->toBe(PipelineStepStatus::Pending)
            ->and(t18fStep($video, 's001')->estimated_cost_usd)->toBe('0.0000')
            ->and(t18fStep($video, 's006')->status)->toBe(PipelineStepStatus::Done);

        t18fRun(t18fStep($video, 's001'));

        expect(ClipFakes::visualOf($video, 's001')?->meta['clip_id'] ?? null)->toBe($clip->getKey())
            ->and(ClipFakes::visualOf($video, 's006')?->getKey())->toBe($s006?->getKey())
            ->and(VisualFakes::requests())->toHaveCount($requests);
    });

    it('keeps a clip that still fits and refreshes its slot', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        $clip = ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        $before = ClipFakes::visualOf($video, 's001');
        expect($before?->meta['slot_ms'] ?? null)->toBe(867);

        t18fAudioDuration($video, 's001', 1_200);
        Bus::fake();
        event(new VideoAudioCompleted($video));

        $after = ClipFakes::visualOf($video, 's001');
        expect(t18fStep($video, 's001')->status)->toBe(PipelineStepStatus::Done)
            ->and($after?->getKey())->toBe($before?->getKey())
            ->and($after?->meta['clip_id'] ?? null)->toBe($clip->getKey())
            ->and($after?->meta['slot_ms'] ?? 0)->toBeGreaterThan(867);

        Bus::assertNothingBatched();
    });

    it('keeps a manual clip that is now too short, with a warning', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $manual = ClipFakes::clip($character, [], 2_000, label: 'aceno');
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        app(CharacterVisuals::class)->chooseClip(t18fStep($video, 's001'), $manual);
        $asset = ClipFakes::visualOf($video, 's001');
        expect(CharacterVisuals::manualClipWarning($asset))->toBeNull();

        t18fAudioDuration($video, 's001', 5_000);
        Bus::fake();
        event(new VideoAudioCompleted($video));

        $after = ClipFakes::visualOf($video, 's001');
        expect(t18fStep($video, 's001')->status)->toBe(PipelineStepStatus::Done)
            ->and($after?->getKey())->toBe($asset?->getKey())
            ->and($after?->meta)->toMatchArray(['clip_id' => $manual->getKey(), 'manual' => true])
            ->and(CharacterVisuals::manualClipWarning($after))->toContain('câmera lenta');

        Bus::assertNothingBatched();

        $this->actingAs(User::factory()->create());
        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $video, 'pageClass' => ViewVideo::class])
            ->assertSee('câmera lenta');
    });

    it('does not reset anything while the render is under way', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        t18fAudioDuration($video, 's001', 10_000);
        t18fRenderUnderway($video);

        expect(app(CharacterVisuals::class)->reconcile($video))->toBe([])
            ->and(t18fStep($video, 's001')->status)->toBe(PipelineStepStatus::Done);
    });
});

describe('M3 — the clip is locked when it is attached', function (): void {
    /**
     * Deletes the clip right after the step is claimed (between the choice and the attach).
     */
    function t18fDeleteClipOnClaim(CharacterClip $clip): void
    {
        $deleted = false;

        DB::listen(function ($query) use (&$deleted, $clip): void {
            if (! $deleted && str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, 'pipeline_steps') && in_array('running', $query->bindings, true)) {
                $deleted = true;
                DB::table('character_clips')->where('id', $clip->getKey())->delete();
            }
        });
    }

    it('chooses another clip when the chosen one is deleted between the choice and the attach', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        $first = ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $second = ClipFakes::clip($character, ['E1', 'G1'], 3_000);
        Bus::fake();
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        t18fDeleteClipOnClaim($first);

        t18fRun(t18fStep($video, 's001'));

        expect(t18fStep($video, 's001')->status)->toBe(PipelineStepStatus::Done)
            ->and(ClipFakes::visualOf($video, 's001')?->meta['clip_id'] ?? null)->toBe($second->getKey())
            ->and(CharacterClip::query()->whereKey($first->getKey())->exists())->toBeFalse();
    });

    it('falls to the reference image, releasing the claim, when no other clip is left', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        $only = ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        Bus::fake();
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        t18fDeleteClipOnClaim($only);

        t18fRun(t18fStep($video, 's001'));

        expect(t18fStep($video, 's001')->status)->toBe(PipelineStepStatus::Done)
            ->and(ClipFakes::visualOf($video, 's001')?->meta['kind'] ?? null)->toBe('image')
            ->and(t18fCharacterRequests())->toHaveCount(1);
    });

    it('«Trocar clipe» refuses a clip deleted after it was loaded, and keeps the scene as it was', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        $matching = ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $other = ClipFakes::clip($character, [], 3_000);
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        $stale = CharacterClip::query()->findOrFail($other->getKey());
        DB::table('character_clips')->where('id', $other->getKey())->delete();

        expect(fn () => app(CharacterVisuals::class)->chooseClip(t18fStep($video, 's001'), $stale))->toThrow(InvalidArgumentException::class)
            ->and(ClipFakes::visualOf($video, 's001')?->meta['clip_id'] ?? null)->toBe($matching->getKey());
    });

    it('deletes the row and keeps the file while a video points to it; a row already gone is not an error', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        $clip = ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $unused = ClipFakes::clip($character, ['E1'], 2_000);
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        $clips = app(CharacterClips::class);

        $clips->delete($clip);
        $clips->delete($unused);
        $clips->delete($unused);

        expect(CharacterClip::query()->count())->toBe(0)
            ->and(Storage::disk('local')->exists($clip->path))->toBeTrue()
            ->and(Storage::disk('local')->exists($unused->path))->toBeFalse();
    });
});

describe('queue failures and waiting steps', function (): void {
    it('keeps the character steps pending when the queue refuses them after the audio, and «Retomar» queues them', function (): void {
        $refuse = false;
        // Only the image jobs are refused: the other listeners of the event (captions, SEO) push as usual.
        UnavailableQueue::install(function (mixed $job) use (&$refuse): bool {
            return $refuse && $job instanceof GenerateSceneImage;
        });
        $video = t18fVideo(t18fReady(), audio: false);
        t18fVisuals()->start($video);
        ClipFakes::audio($video);
        $refuse = true;

        event(new VideoAudioCompleted($video));

        $ids = [(string) t18fStep($video, 's001')->getKey(), (string) t18fStep($video, 's006')->getKey()];
        foreach ($ids as $id) {
            expect(PipelineStep::query()->findOrFail($id)->status)->toBe(PipelineStepStatus::Pending)
                ->and(SceneImageMarkers::isQueued($id))->toBeFalse();
        }

        $stuck = collect(app(VideoProduction::class)->stuckSteps($video))->map(fn (PipelineStep $step): string => (string) $step->getKey())->all();
        expect($stuck)->toContain(...$ids);

        $refuse = false;
        Bus::fake();
        $attempt = app(VideoProduction::class)->resumeWithoutApproval($video);

        expect($attempt->resumed)->toBeTrue();
        Bus::assertBatched(function (PendingBatch $batch) use ($ids): bool {
            $queued = $batch->jobs->pluck('stepId')->all();

            return array_diff($ids, $queued) === [];
        });
    });

    it('does not fail the waiting character steps when the queue refuses everything at «Produzir»', function (): void {
        config()->set('services.elevenlabs.key', 'sk_test_t18f');
        AudioFakes::price();
        MusicFakes::price();
        AudioFakes::fakeApi();
        UnavailableQueue::install();
        $revision = ClipFakes::revision(t18fReady());

        try {
            app(VideoProduction::class)->start($revision);
            $this->fail('ProductionDispatchFailed expected');
        } catch (ProductionDispatchFailed $failed) {
            $video = $failed->video;
            // Six audio, three images, the track and the thumbnail: the two character steps wait for the audio.
            expect($failed->failedSteps)->toBe(11);
        }

        foreach (['s001', 's006'] as $sceneId) {
            expect(t18fStep($video, $sceneId)->status)->toBe(PipelineStepStatus::Pending)
                ->and(t18fStep($video, $sceneId)->error)->toBeNull()
                ->and(app(AudioStepMarkers::class)->isQueued((string) t18fStep($video, $sceneId)->getKey()))->toBeFalse();
        }
        expect(t18fVisuals()->stepsWaitingForAudio($video))->toHaveCount(2);
    });

    it('«Tentar de novo» on a failed step that waits for the audio queues nothing now', function (): void {
        Bus::fake();
        $video = t18fVideo(t18fReady(), audio: false);
        t18fVisuals()->start($video);
        $step = t18fStep($video, 's001');
        $step->forceFill(['status' => PipelineStepStatus::Failed, 'error' => 'x'])->save();

        expect(t18fVisuals()->retry($step))->toBeTrue();

        $step->refresh();
        expect($step->status)->toBe(PipelineStepStatus::Pending)
            ->and(SceneImageMarkers::isQueued((string) $step->getKey()))->toBeFalse()
            ->and(t18fVisuals()->stepsWaitingForAudio($video))->toContain((string) $step->getKey())
            ->and(app(VideoProduction::class)->stuckSteps($video))->toBe([]);

        Bus::assertNotDispatched(GenerateSceneImage::class);
    });
});

describe('guards on the manual actions', function (): void {
    it('refuses «Trocar clipe», «Usar imagem» and «Voltar à escolha automática» while the render runs', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $other = ClipFakes::clip($character, [], 3_000);
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        $step = t18fStep($video, 's001');
        $before = ClipFakes::visualOf($video, 's001');
        t18fRenderUnderway($video);

        expect(fn () => app(CharacterVisuals::class)->chooseClip($step, $other))->toThrow(RenderInProgress::class)
            ->and(fn () => t18fVisuals()->useImage($step))->toThrow(RenderInProgress::class)
            ->and(fn () => t18fVisuals()->returnToAutomatic($step))->toThrow(RenderInProgress::class)
            ->and(ClipFakes::visualOf($video, 's001')?->getKey())->toBe($before?->getKey())
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(SceneImageMarkers::hasUseImage((string) $step->getKey()))->toBeFalse();
    });

    it('refuses «Trocar clipe» while a job is queued for the step', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $other = ClipFakes::clip($character, [], 3_000);
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        $step = t18fStep($video, 's001');
        SceneImageMarkers::markQueued((string) $step->getKey());

        expect(fn () => app(CharacterVisuals::class)->chooseClip($step, $other))->toThrow(InvalidArgumentException::class)
            ->and(ClipFakes::visualOf($video, 's001')?->meta['clip_id'] ?? null)->not->toBe($other->getKey());
    });

    it('«Usar imagem» and «Voltar à escolha automática» write nothing when a job is already queued (L2)', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        $step = t18fStep($video, 's001');
        $stepId = (string) $step->getKey();
        $estimate = $step->estimated_cost_usd;
        SceneImageMarkers::markQueued($stepId);
        Bus::fake();

        expect(t18fVisuals()->useImage($step))->toBeFalse()
            ->and(t18fVisuals()->returnToAutomatic($step))->toBeFalse();

        $step->refresh();
        expect($step->status)->toBe(PipelineStepStatus::Done)
            ->and($step->estimated_cost_usd)->toBe($estimate)
            ->and(SceneImageMarkers::hasUseImage($stepId))->toBeFalse();

        Bus::assertNotDispatched(GenerateSceneImage::class);
    });

    it('does not serve a video file that is not a bank clip (no meta.kind)', function (): void {
        $this->actingAs(User::factory()->create());
        $video = VisualFakes::video();
        $asset = RenderFakes::asset($video, null, AssetType::Visual, 's001', 'characters/x/clips/a.mp4', 'mp4-bytes');

        $this->get(AssetMediaController::url($asset))->assertNotFound();
    });
});

describe('L3 — «Refazer imagem» and «Voltar à escolha automática»', function (): void {
    it('«Refazer imagem» keeps the mode a manual image already had', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        t18fVisuals()->useImage(t18fStep($video, 's001'));
        expect(ClipFakes::visualOf($video, 's001')?->meta)->toMatchArray(['kind' => 'image', 'manual' => true]);

        t18fVisuals()->redo(t18fStep($video, 's001'));

        expect(ClipFakes::visualOf($video, 's001')?->meta)->toMatchArray(['kind' => 'image', 'manual' => true])
            ->and(t18fCharacterRequests())->toHaveCount(3);
    });

    it('returns a manual image to the matching clip, without cost', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        $clip = ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        $step = t18fStep($video, 's001');
        t18fVisuals()->useImage($step);
        $requests = count(VisualFakes::requests());

        expect(t18fVisuals()->automaticEstimate($step))->toBe('0.0000')
            ->and(t18fVisuals()->returnToAutomatic($step))->toBeTrue();

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(ClipFakes::visualOf($video, 's001')?->meta)->toMatchArray(['kind' => 'clip', 'clip_id' => $clip->getKey(), 'manual' => false])
            ->and(VisualFakes::requests())->toHaveCount($requests);
    });

    it('returns a manual clip to the automatic choice, and the estimate says when it becomes an image', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        $matching = ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $other = ClipFakes::clip($character, [], 3_000);
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        $step = t18fStep($video, 's001');
        app(CharacterVisuals::class)->chooseClip($step, $other);
        expect(ClipFakes::visualOf($video, 's001')?->meta['clip_id'] ?? null)->toBe($other->getKey());

        // The automatic choice is the matching clip: free.
        expect(t18fVisuals()->automaticEstimate($step))->toBe('0.0000');

        // Without the matching clip it would be an image (the character estimate).
        DB::table('character_clips')->where('id', $matching->getKey())->delete();
        expect(t18fVisuals()->automaticEstimate($step))->toBe('0.0439');
    });

    it('is offered on the video page only for a manual choice, and returns it to the automatic one', function (): void {
        VisualFakes::fakeApi();
        $this->actingAs(User::factory()->create());
        $character = t18fReady();
        $matching = ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $other = ClipFakes::clip($character, [], 3_000);
        $video = t18fVideo($character);
        t18fVisuals()->start($video);
        $step = t18fStep($video, 's001');

        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $video, 'pageClass' => ViewVideo::class])
            ->assertActionHidden(TestAction::make('automaticChoice')->table($step));

        app(CharacterVisuals::class)->chooseClip($step, $other);

        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $video, 'pageClass' => ViewVideo::class])
            ->assertActionVisible(TestAction::make('automaticChoice')->table($step))
            ->callAction(TestAction::make('automaticChoice')->table($step))
            ->assertNotified('Cena s001 na escolha automática');

        expect(ClipFakes::visualOf($video, 's001')?->meta)->toMatchArray(['clip_id' => $matching->getKey(), 'manual' => false]);
    });
});

describe('L4 — a scene without valid codes', function (): void {
    /**
     * Makes s006 a character scene without a valid code (`wave` is not one of the character's codes).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    function t18fNoCodes(array $data): array
    {
        foreach ($data['scenes'] as $index => $scene) {
            if ($scene['scene_id'] === 's006') {
                $data['scenes'][$index]['character'] = ['pose' => 'wave'];
            }
        }

        return $data;
    }

    it('prefers a clip without codes, even a longer one', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $neutral = ClipFakes::clip($character, [], 3_000, label: 'neutro');
        $video = t18fVideo($character, payload: t18fNoCodes(...));

        t18fVisuals()->start($video);

        expect(ClipFakes::visualOf($video, 's006')?->meta)->toMatchArray(['clip_id' => $neutral->getKey(), 'fallback' => null]);
    });

    it('takes a clip with codes when there is no neutral one, and records the fallback in the asset', function (): void {
        VisualFakes::fakeApi();
        $character = t18fReady();
        $coded = ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $video = t18fVideo($character, payload: t18fNoCodes(...));

        t18fVisuals()->start($video);

        expect(ClipFakes::visualOf($video, 's006')?->meta)->toMatchArray(['clip_id' => $coded->getKey(), 'fallback' => CharacterChoice::FALLBACK_NO_NEUTRAL_CLIP])
            ->and(ClipFakes::visualOf($video, 's001')?->meta)->toMatchArray(['clip_id' => $coded->getKey(), 'fallback' => null]);
    });
});

describe('clip chooser rules (L1, L4, L11, slot)', function (): void {
    it('accepts no clip for a scene whose slot is unknown, whatever its length', function (): void {
        $scenes = t18fScenes(['s001' => [0, []]]);
        $clip = t18fClipRow('a', 600_000);

        expect(t18fPicked(CharacterClipChooser::choose('ch', $scenes, [], [$clip], [])))->toBe(['s001' => null])
            ->and(CharacterClipChooser::matches($scenes[0], null, $clip))->toBeFalse()
            ->and(CharacterClipChooser::matches($scenes[0], 1_000, $clip))->toBeTrue();
    });

    it('wants a landscape clip for a long video; portrait clips are for Shorts', function (): void {
        $scenes = t18fScenes(['s001' => [0, []]]);
        $portrait = t18fClipRow('p', 8_000, [], 720, 1280);
        $square = t18fClipRow('q', 8_000, [], 1000, 1000);
        $landscape = t18fClipRow('l', 9_000, [], 1920, 1080);
        $slots = ['s001' => 1_000];

        expect(t18fPicked(CharacterClipChooser::choose('ch', $scenes, $slots, [$portrait, $square], [])))->toBe(['s001' => null])
            ->and(t18fPicked(CharacterClipChooser::choose('ch', $scenes, $slots, [$portrait, $square, $landscape], [])))->toBe(['s001' => 'l'])
            ->and(t18fPicked(CharacterClipChooser::choose('ch', $scenes, $slots, [$portrait, $landscape], [], kind: VideoKind::Short)))->toBe(['s001' => 'p']);
    });

    it('treats the clip stored on a finished neighbour as the one it really uses (L1)', function (): void {
        $scenes = t18fScenes(['s005' => [4, []], 's006' => [5, []], 's007' => [6, []]]);
        $slots = ['s005' => 1_000, 's006' => 1_000, 's007' => 1_000];
        $clips = [t18fClipRow('a', 2_000), t18fClipRow('b', 2_000)];

        $pass = CharacterClipChooser::choose('ch', $scenes, $slots, $clips, []);
        // s005 is finished on `b` (not what this pass would pick): s006 avoids `b`.
        $previousStored = CharacterClipChooser::choose('ch', $scenes, $slots, $clips, [], ['s005' => 'b']);
        // s007 is finished on `a`: s006 avoids it too, besides s005's choice `a`: only `b` is left.
        $nextStored = CharacterClipChooser::choose('ch', $scenes, $slots, $clips, [], ['s007' => 'a']);

        expect(t18fPicked($pass))->toBe(['s005' => 'a', 's006' => 'b', 's007' => 'a'])
            ->and($previousStored['s006']->clip?->getKey())->toBe('a')
            ->and($nextStored['s006']->clip?->getKey())->toBe('b');
    });
});

describe('L5 — the modal and the Gemini key count a predicted clip as a possible image', function (): void {
    it('plans the image a predicted clip would cost, and blocks «Produzir» without the Gemini key', function (): void {
        config()->set('services.elevenlabs.key', 'sk_test_t18f');
        AudioFakes::price();
        MusicFakes::price();
        AudioFakes::fakeApi();
        $character = t18fReady();
        // Long clips fit every estimated slot: both character scenes are predicted as clips.
        ClipFakes::clip($character, ['E1', 'G1', 'E2'], 600_000);
        // Template scenes need no image: the only Gemini use left is a clip that may turn into an image.
        $revision = ClipFakes::revision($character, payload: function (array $data): array {
            foreach ($data['scenes'] as $index => $scene) {
                if (in_array($scene['scene_id'], ['s003', 's004', 's005'], true)) {
                    $data['scenes'][$index]['visual'] = ['type' => 'template', 'template' => 'timeline', 'params' => ['year' => '1854', 'label' => 'x']];
                }
            }

            return $data;
        });
        $draft = app(VideoProduction::class)->draft($revision);
        $plans = collect(t18fVisuals()->plan($draft))->keyBy(fn ($plan): string => $plan->sceneId());

        expect($plans->keys()->all())->toBe(['s001', 's006'])
            ->and($plans['s001']->usesClip())->toBeTrue()
            ->and($plans['s001']->reused)->toBeTrue()
            ->and($plans['s001']->imageFallbackUsd)->toBe('0.0439')
            ->and($plans['s001']->needsImage())->toBeTrue();

        config()->set('services.gemini.key', '');

        expect(app(VideoProduction::class)->blockers($revision))
            ->toContain('GEMINI_API_KEY não está configurada no .env.')
            ->not->toContain('GEMINI_API_KEY não está configurada no .env (arte da thumbnail).');
    });
});

describe('L6 — clip upload staging', function (): void {
    it('limits panel uploads to 60 MB', function (): void {
        expect(ClipsRelationManager::MAX_UPLOAD_MB)->toBe(60);
    });

    it('stages each upload in its own folder and removes it afterwards', function (): void {
        $this->actingAs(User::factory()->create());
        ClipFakes::fakeProbe();
        $character = Character::factory()->reference()->create();

        Livewire::test(ClipsRelationManager::class, ['ownerRecord' => $character, 'pageClass' => EditCharacter::class])
            ->callAction(TestAction::make('upload')->table(), [
                'files' => [
                    UploadedFile::fake()->createWithContent('a.mp4', 'clip-a')->mimeType('video/mp4'),
                    UploadedFile::fake()->createWithContent('b.mp4', 'clip-b')->mimeType('video/mp4'),
                ],
            ])
            ->assertNotified('Clipes enviados');

        $staged = array_filter(
            Storage::disk('local')->allFiles('characters/'.$character->getKey()),
            static fn (string $path): bool => str_contains($path, 'clips-staging'),
        );
        $folders = array_filter(
            Storage::disk('local')->directories('characters/'.$character->getKey()),
            static fn (string $path): bool => str_contains($path, 'clips-staging'),
        );

        expect($character->clips()->count())->toBe(2)
            ->and($staged)->toBe([])
            ->and($folders)->toBe([]);

        // Each probe call saw a path inside a per-upload folder, never the shared one.
        $paths = array_map(static fn (Request $request): string => (string) $request['path'], ClipFakes::probeRequests());
        expect($paths)->toHaveCount(2);
        foreach ($paths as $path) {
            expect($path)->toMatch('#^characters/[0-9a-f-]{36}/clips-staging-[0-9a-z]{26}/#');
        }
    });

    it('removes the staging folders older than a day, keeps the recent ones and the bank', function (): void {
        $disk = Storage::disk('local');
        $old = time() - 2 * 86_400;
        $files = [
            'characters/c1/clips-staging/old.mp4' => $old,
            'characters/c1/clips-staging/new.mp4' => null,
            'characters/c1/clips-staging-01old/a.mp4' => $old,
            'characters/c1/clips-staging-01new/a.mp4' => null,
            'characters/c1/clips-staging-01mix/old.mp4' => $old,
            'characters/c1/clips-staging-01mix/new.mp4' => null,
            'characters/c1/clips/keep.mp4' => $old,
        ];

        foreach ($files as $path => $time) {
            $disk->put($path, 'x');
            if ($time !== null) {
                touch($disk->path($path), $time);
            }
        }

        $this->artisan('pipeline:clips-staging-clean')->expectsOutput('3 arquivo(s) temporário(s) removido(s).')->assertSuccessful();

        expect($disk->exists('characters/c1/clips-staging/old.mp4'))->toBeFalse()
            ->and($disk->exists('characters/c1/clips-staging/new.mp4'))->toBeTrue()
            ->and($disk->exists('characters/c1/clips-staging-01old/a.mp4'))->toBeFalse()
            ->and($disk->directoryExists('characters/c1/clips-staging-01old'))->toBeFalse()
            ->and($disk->exists('characters/c1/clips-staging-01new/a.mp4'))->toBeTrue()
            ->and($disk->exists('characters/c1/clips-staging-01mix/new.mp4'))->toBeTrue()
            ->and($disk->exists('characters/c1/clips-staging-01mix/old.mp4'))->toBeFalse()
            ->and($disk->exists('characters/c1/clips/keep.mp4'))->toBeTrue();
    });

    it('is scheduled every day, and refuses a bad --days', function (): void {
        $commands = collect(app(Schedule::class)->events())->map(fn ($event): string => (string) $event->command)->all();

        expect(implode("\n", $commands))->toContain('pipeline:clips-staging-clean');

        $this->artisan('pipeline:clips-staging-clean --days=abc')->assertFailed();
    });
});

describe('L7 — big reference images', function (): void {
    it('sends an image above the limit as a downscaled JPEG, and keeps the original sha256 in the hash', function (): void {
        VisualFakes::fakeApi();
        config()->set('pipeline.visuals.max_reference_image_bytes', 5_000);
        $character = Character::factory()->reference()->create(['name' => 'Professor Cogwick']);
        $images = app(CharacterImages::class);
        $big = CharacterFixtures::png(3_000, 1_688, 5);
        $images->approve($images->add($character, CharacterImageRole::Sheet, $big, 'folha grande'));
        $images->approve($images->add($character, CharacterImageRole::Set, CharacterFixtures::png(seed: 2), 'oficina'));
        $character->refresh();
        expect(strlen($big))->toBeGreaterThan(5_000);

        $video = t18fVideo($character);
        t18fVisuals()->start($video);

        $request = t18fCharacterRequests()[0] ?? null;
        $input = $request?->data()['input'] ?? [];
        $sent = getimagesizefromstring(base64_decode((string) $input[0]['data']));
        $scenePrompt = VisualScript::for($video)->characterScene('s001')?->prompt;

        expect($input[0]['mime_type'])->toBe('image/jpeg')
            ->and($sent[0] ?? null)->toBe(ReferenceImageFitter::LONGEST_SIDE)
            ->and($sent[1] ?? null)->toBe(864)
            // The small set is sent untouched.
            ->and($input[1]['mime_type'])->toBe('image/png')
            ->and(base64_decode($input[1]['data']))->toBe(CharacterFixtures::png(seed: 2))
            ->and(t18fStep($video, 's001')->status)->toBe(PipelineStepStatus::Done)
            ->and($scenePrompt?->references[0]->sha256)->toBe(hash('sha256', $big))
            // The disk still holds the original.
            ->and(hash('sha256', (string) Storage::disk('local')->get((string) $character->approvedImage(CharacterImageRole::Sheet)?->path)))->toBe(hash('sha256', $big));

        $hash = $scenePrompt?->inputHash();
        config()->set('pipeline.visuals.max_reference_image_bytes', 6_000);
        expect(VisualScript::for($video)->characterScene('s001')?->prompt->inputHash())->not->toBe($hash);
    });

    it('sends an image within the limit as it is', function (): void {
        $png = CharacterFixtures::png(seed: 4);

        expect(ReferenceImageFitter::fit($png, 'image/png'))->toBe(['bytes' => $png, 'mime' => 'image/png'])
            ->and(ReferenceImageFitter::fit('not an image '.str_repeat('x', ReferenceImageFitter::maxBytes()), 'image/png'))->toBeNull();
    });
});

describe('the reference image cost uses the real tokens', function (): void {
    it('records the ledger from the response usage, which differs from the estimate', function (): void {
        VisualFakes::fakeApi(fn (Request $request): mixed => VisualFakes::outputImage(VisualFakes::pngFor($request), VisualFakes::usage(input: 2_400, image: 1_120, thought: 600)));
        $video = t18fVideo(t18fReady());

        t18fVisuals()->start($video);

        $step = t18fStep($video, 's001');
        $rows = CostLedger::query()->where('pipeline_step_id', $step->getKey())->get();
        $total = array_reduce($rows->all(), fn (string $sum, CostLedger $row): string => bcadd($sum, (string) $row->cost_usd, 4), '0');

        expect($step->estimated_cost_usd)->toBe('0.0439')
            ->and($rows->pluck('units')->map(fn (string $units): int => (int) $units)->sort()->values()->all())->toBe([600, 1_120, 2_400])
            // 1120 × 30/1M + 600 × 7.5/1M + 2400 × 1.5/1M
            ->and($total)->toBe('0.0417')
            ->and($total)->not->toBe((string) $step->estimated_cost_usd);
    });
});
