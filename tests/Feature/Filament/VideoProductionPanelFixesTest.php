<?php

declare(strict_types=1);

use App\Domain\Production\VideoProduction;
use App\Domain\Seo\VideoSeo;
use App\Domain\Visuals\SceneImageMarkers;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Events\VideoAudioCompleted;
use App\Filament\Resources\Scripts\Pages\ViewScript;
use App\Filament\Resources\Videos\Pages\ViewVideo;
use App\Filament\Resources\Videos\RelationManagers\StepsRelationManager;
use App\Filament\Resources\Videos\VideoResource;
use App\Jobs\Music\GenerateMusic;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\ScriptRevision;
use App\Models\User;
use App\Models\Video;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\AudioFakes;
use Tests\Support\MusicFakes;
use Tests\Support\UnavailableQueue;
use Tests\Support\VisualFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    Event::fake([VideoAudioCompleted::class]);
    config()->set('services.elevenlabs.key', 'sk_test_t14d_panel');
    config()->set('services.gemini.key', 'AIza-test-t14d-panel');
    AudioFakes::price();
    MusicFakes::price();
    VisualFakes::price();
    AudioFakes::fakeApi();
    $this->actingAs(User::factory()->create());
});

/**
 * The contract example (s005 `stock`) with s003 `ai_image` and s004 `ai_video`, with the track.
 */
function t14dPanelRevision(): ScriptRevision
{
    return AudioFakes::revision(payload: function (array $payload): array {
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

function t14dPanelStep(Video $video, PipelineStepName $name, ?string $sceneKey = null): PipelineStep
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('step', $name)->where('scene_key', $sceneKey)->sole();
}

/**
 * A finished step with a media file of `$type` on disk.
 */
function t14dPanelMedia(PipelineStep $step, AssetType $type, string $extension, string $bytes): Asset
{
    $path = ($type === AssetType::Music ? 'music/' : 'images/').hash('sha256', $step->getKey()).'/'.Str::lower((string) Str::ulid()).'.'.$extension;
    Storage::disk('local')->put($path, $bytes);
    $step->forceFill(['status' => PipelineStepStatus::Done, 'finished_at' => now()])->save();

    return Asset::query()->create([
        'video_id' => $step->video_id,
        'pipeline_step_id' => $step->getKey(),
        'type' => $type,
        'scene_key' => $step->scene_key,
        'disk' => 'local',
        'path' => $path,
        'meta' => ['reused_from_asset_id' => null],
        'checksum' => hash('sha256', $bytes),
        'input_hash' => hash('sha256', $path),
    ]);
}

function t14dPanelVideo(): Video
{
    Bus::fake();

    return app(VideoProduction::class)->start(t14dPanelRevision());
}

/**
 * A generated SEO with a chapters block, never edited.
 *
 * @return array<string, mixed>
 */
function t14dSeo(): array
{
    return [
        'title' => 'Why elevators almost never fall',
        'description' => "Intro\n\n0:00 Intro\n0:20 Brake\n0:40 Outro",
        'tags' => ['elevators', 'safety brake'],
        VideoSeo::CHAPTERS_BLOCK => "0:00 Intro\n0:20 Brake\n0:40 Outro",
        VideoSeo::WARNINGS => [],
    ];
}

describe('«Produzir» never answers with a 500 (M1, L6)', function (): void {
    it('goes to the video with a notification when the queue refuses the jobs, and «Retomar» queues them later', function (): void {
        UnavailableQueue::install();
        $revision = t14dPanelRevision();

        $page = Livewire::test(ViewScript::class, ['record' => $revision->script_id])
            ->callAction('produce')
            ->assertNotified('Vídeo criado, mas a fila não aceitou os jobs');

        $video = Video::query()->sole();
        $page->assertRedirect(VideoResource::getUrl('view', ['record' => $video]));
        expect(t14dPanelStep($video, PipelineStepName::Music)->error)->toBe(VideoProduction::QUEUE_UNAVAILABLE);

        Bus::fake();
        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertActionVisible('resume')
            ->callAction('resume')
            ->assertNotified('Vídeo retomado');

        expect(t14dPanelStep($video, PipelineStepName::Music)->status)->toBe(PipelineStepStatus::Pending);
        Bus::assertDispatched(GenerateMusic::class);
        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])->assertActionHidden('resume');
    });

    it('turns an unexpected error into a notification and logs it', function (): void {
        Log::spy();
        Bus::fake();
        Event::listen('eloquent.creating: '.Video::class, function (): void {
            throw new RuntimeException('database gone');
        });
        $revision = t14dPanelRevision();

        Livewire::test(ViewScript::class, ['record' => $revision->script_id])
            ->callAction('produce')
            ->assertNotified('Não foi possível produzir')
            ->assertNoRedirect();

        expect(Video::query()->count())->toBe(0);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $context['exception'] instanceof RuntimeException
            && $context['exception']->getMessage() === 'database gone')->once();
    });
});

describe('image redo/retry when a job is already queued (L1)', function (): void {
    it('«Refazer imagem» refuses without touching the step', function (): void {
        $video = t14dPanelVideo();
        $step = t14dPanelStep($video, PipelineStepName::Visual, 's003');
        t14dPanelMedia($step, AssetType::Visual, 'png', VisualFakes::png());
        $step->forceFill(['estimated_cost_usd' => '0.0100'])->save();
        expect(SceneImageMarkers::isQueued((string) $step->getKey()))->toBeTrue();
        Bus::fake();

        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $video, 'pageClass' => ViewVideo::class])
            ->callAction(TestAction::make('redoImage')->table($step))
            ->assertNotified('Já está na fila');

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($step->estimated_cost_usd)->toBe('0.0100')
            ->and(SceneImageMarkers::hasRedo((string) $step->getKey()))->toBeFalse();
        Bus::assertNothingDispatched();
    });

    it('«Tentar de novo» refuses without touching the step', function (): void {
        $video = t14dPanelVideo();
        $step = t14dPanelStep($video, PipelineStepName::Visual, 's004');
        $step->forceFill(['status' => PipelineStepStatus::Failed, 'error' => 'Recusada.', 'estimated_cost_usd' => '0.0100'])->save();
        Bus::fake();

        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $video, 'pageClass' => ViewVideo::class])
            ->callAction(TestAction::make('retryImage')->table($step))
            ->assertNotified('Já está na fila');

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toBe('Recusada.')
            ->and($step->estimated_cost_usd)->toBe('0.0100');
        Bus::assertNothingDispatched();
    });
});

describe('media route', function (): void {
    it('answers a Range request on the track with 206', function (): void {
        $video = t14dPanelVideo();
        $asset = t14dPanelMedia(t14dPanelStep($video, PipelineStepName::Music), AssetType::Music, 'mp3', MusicFakes::mp3());

        $this->get(route('filament.admin.media.asset', ['asset' => $asset->getKey()]), ['Range' => 'bytes=0-99'])
            ->assertStatus(206)
            ->assertHeader('Content-Length', '100')
            ->assertHeader('Content-Type', 'audio/mpeg');
    });

    it('answers 404 for an image asset stored as SVG', function (): void {
        $video = t14dPanelVideo();
        $asset = t14dPanelMedia(t14dPanelStep($video, PipelineStepName::Visual, 's003'), AssetType::Visual, 'svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $this->get(route('filament.admin.media.asset', ['asset' => $asset->getKey()]))->assertNotFound();
    });
});

describe('«Editar SEO»', function (): void {
    it('shows the counters as hints and updates them while typing', function (): void {
        $video = t14dPanelVideo();
        $video->forceFill(['seo' => t14dSeo()])->save();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->mountAction('editSeo')
            ->assertMountedActionModalSee('31 / 100 caracteres')
            ->assertMountedActionModalSee(sprintf('%d / 5.000 bytes (UTF-8)', strlen(t14dSeo()['description'])))
            ->assertMountedActionModalSee('24 / 500 caracteres')
            // The live field re-renders the modal (a Filament partial) with the new count.
            ->setActionData(['title' => str_repeat('T', 101)])
            ->assertMountedActionModalSee('101 / 100 caracteres');
    });

    it('refuses a whitespace-only title and saves nothing', function (): void {
        $video = t14dPanelVideo();
        $video->forceFill(['seo' => t14dSeo()])->save();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->mountAction('editSeo')
            ->setActionData(['title' => '   '])
            ->callMountedAction()
            ->assertHasActionErrors(['title' => 'required']);

        expect($video->refresh()->seo['title'])->toBe('Why elevators almost never fall')
            ->and(VideoSeo::isEdited($video->seo))->toBeFalse();
    });

    it('refuses to save a form opened before new audio changed the chapters (L5)', function (): void {
        $video = t14dPanelVideo();
        $video->forceFill(['seo' => t14dSeo()])->save();

        $form = Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->mountAction('editSeo')
            ->setActionData(['title' => 'Edited title']);

        // A BuildSeo with new audio refreshes the chapters while the form is open.
        $video->forceFill(['seo' => [...t14dSeo(), VideoSeo::CHAPTERS_BLOCK => "0:00 Intro\n0:25 Brake\n0:45 Outro"]])->save();

        $form->callMountedAction()->assertNotified('SEO não salvo');
        expect($video->refresh()->seo['title'])->toBe('Why elevators almost never fall');

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->mountAction('editSeo')
            ->setActionData(['title' => 'Edited title'])
            ->callMountedAction()
            ->assertNotified('SEO salvo');
        expect($video->refresh()->seo['title'])->toBe('Edited title');
    });
});
