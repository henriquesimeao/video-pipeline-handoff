<?php

declare(strict_types=1);

use App\Domain\Thumbnails\ThumbnailArtGenerator;
use App\Domain\Thumbnails\ThumbnailAssets;
use App\Domain\Thumbnails\ThumbnailCompositor;
use App\Domain\Thumbnails\ThumbnailProduction;
use App\Domain\Visuals\SceneImageMarkers;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Filament\Resources\Videos\Pages\ViewVideo;
use App\Filament\Resources\Videos\RelationManagers\StepsRelationManager;
use App\Filament\Resources\Videos\Schemas\ThumbnailSection;
use App\Http\Controllers\AssetMediaController;
use App\Jobs\Thumbnails\ComposeThumbnail;
use App\Jobs\Visuals\GenerateThumbnailArt;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\User;
use App\Models\Video;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\AudioFakes;
use Tests\Support\RenderFakes;
use Tests\Support\ThumbnailFakes;
use Tests\Support\VisualFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    RenderFakes::configure();
    RenderFakes::fakeService();
    ThumbnailFakes::snapshots();
    config()->set('services.elevenlabs.key', 'sk_test_t15_panel');
    config()->set('services.gemini.key', 'AIza-test-t15-panel');
    config()->set('pipeline.visuals.thinking_level', null);
    config()->set('pipeline.visuals.estimated_thought_tokens', 900);
    AudioFakes::fakeApi();
    VisualFakes::prices();
    VisualFakes::fakeApi();
    Bus::fake();
    $this->actingAs(User::factory()->create());
});

/**
 * A video of the example ready to render, with its thumbnail art and, with `$compose`, its three options.
 */
function panelThumbVideo(bool $compose = true): Video
{
    $video = RenderFakes::readyVideo();
    $step = app(ThumbnailProduction::class)->start($video);

    $art = (new GenerateThumbnailArt((string) $step->getKey()))->withFakeQueueInteractions();
    $art->handle(app(ThumbnailArtGenerator::class));

    if ($compose) {
        (new ComposeThumbnail((string) $step->getKey(), null, 'run-panel'))->withFakeQueueInteractions()->handle(app(ThumbnailCompositor::class));
    }
    ThumbnailFakes::composeEnded((string) $step->getKey());

    return $video->refresh();
}

function panelThumbStep(Video $video): PipelineStep
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Thumbnail)->sole();
}

function thumbAction(string $name): TestAction
{
    return TestAction::make($name)->schemaComponent(ThumbnailSection::ACTIONS_KEY, 'infolist');
}

describe('«Thumbnail» section', function (): void {
    it('shows the three options through the media route and says none is chosen', function (): void {
        $video = panelThumbVideo();
        $options = app(ThumbnailAssets::class)->options($video);

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertSee('Texto à esquerda')
            ->assertSee('Faixa inferior')
            ->assertSee('Centralizado')
            ->assertSee(AssetMediaController::url($options[0]), escape: false)
            ->assertSee('CABLE SNAPS?')
            ->assertSee('Nenhuma escolhida ainda')
            ->assertDontSee($options[0]->path);
    });

    it('«Escolher» marks the option as the video thumbnail', function (): void {
        $video = panelThumbVideo();
        $bottom = app(ThumbnailAssets::class)->options($video)[1];

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->callAction(thumbAction('chooseThumbnailBottom'))
            ->assertNotified('Thumbnail escolhida: Faixa inferior')
            ->assertSee('✓ escolhida')
            ->assertActionDisabled(thumbAction('chooseThumbnailBottom'));

        expect($video->refresh()->thumbnail_asset_id)->toBe($bottom->getKey());
    });

    it('«Editar texto» recomposes with the new text, without Gemini, and checks the 40 characters', function (): void {
        $video = panelThumbVideo();
        $calls = count(VisualFakes::requests());
        Bus::fake();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->mountAction(thumbAction('editThumbnailText'))
            ->assertSchemaStateSet(['text' => 'CABLE SNAPS?']);

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->callAction(thumbAction('editThumbnailText'), ['text' => str_repeat('a', 41)])
            ->assertHasActionErrors(['text' => 'max']);
        Bus::assertNotDispatched(ComposeThumbnail::class);

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->callAction(thumbAction('editThumbnailText'), ['text' => 'Freio secreto'])
            ->assertHasNoActionErrors()
            ->assertNotified('Recompondo a thumbnail…');

        Bus::assertDispatched(ComposeThumbnail::class, fn (ComposeThumbnail $job): bool => $job->text === 'Freio secreto');
        expect(count(VisualFakes::requests()))->toBe($calls);
    });

    it('«Refazer arte» shows the estimate and queues a new art', function (): void {
        $video = panelThumbVideo();
        Bus::fake();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->mountAction(thumbAction('redoThumbnailArt'))
            ->assertMountedActionModalSee('Custo estimado: US$ 0,0406')
            ->callMountedAction()
            ->assertNotified('Arte da thumbnail na fila');

        Bus::assertDispatched(GenerateThumbnailArt::class, fn (GenerateThumbnailArt $job): bool => $job->force);
        expect(panelThumbStep($video)->status)->toBe(PipelineStepStatus::Pending);
    });

    it('disables the actions while the art or the options are being made', function (): void {
        $video = panelThumbVideo();
        SceneImageMarkers::markQueued((string) panelThumbStep($video)->getKey());

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertActionDisabled(thumbAction('chooseThumbnailLeft'))
            ->assertActionDisabled(thumbAction('editThumbnailText'))
            ->assertActionDisabled(thumbAction('redoThumbnailArt'));
    });

    it('says so while the options are being composed', function (): void {
        $video = panelThumbVideo(compose: false);
        // A composition queued (its unique lock held).
        app(ThumbnailProduction::class)->compose(panelThumbStep($video));

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertSee('Compondo as 3 opções…')
            ->assertActionDisabled(thumbAction('editThumbnailText'));
    });
});

describe('steps table', function (): void {
    it('lists the thumbnail step with its art and offers «Tentar de novo» when it failed', function (): void {
        $video = panelThumbVideo();
        $step = panelThumbStep($video);
        $art = app(ThumbnailAssets::class)->art($video);

        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $video, 'pageClass' => ViewVideo::class])
            ->assertCanSeeTableRecords([$step])
            ->assertSee(AssetMediaController::url($art), escape: false)
            ->assertActionHidden(TestAction::make('retryThumbnail')->table($step));

        $step->forceFill(['status' => PipelineStepStatus::Failed, 'error' => 'Thumbnail: x'])->save();
        Bus::fake();

        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $video, 'pageClass' => ViewVideo::class])
            ->callAction(TestAction::make('retryThumbnail')->table($step))
            ->assertNotified('Thumbnail na fila');

        Bus::assertDispatched(GenerateThumbnailArt::class, fn (GenerateThumbnailArt $job): bool => $job->stepId === $step->getKey() && ! $job->force);
    });
});

describe('media route', function (): void {
    it('serves thumbnail options and the art as images to the signed-in user only', function (): void {
        $video = panelThumbVideo();
        $option = app(ThumbnailAssets::class)->options($video)[0];
        $art = app(ThumbnailAssets::class)->art($video);

        $this->get(AssetMediaController::url($option))->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(AssetMediaController::url($art))->assertOk()->assertHeader('Content-Type', 'image/png');

        Storage::disk('local')->delete($option->path);
        $this->get(AssetMediaController::url($option))->assertNotFound();

        auth()->logout();
        $this->get(AssetMediaController::url($art))->assertRedirect();
    });

    it('downloads a thumbnail option, and refuses a thumbnail asset that is not PNG or JPEG (T15b)', function (): void {
        $video = panelThumbVideo();
        $option = app(ThumbnailAssets::class)->options($video)[0];

        $this->get(AssetMediaController::downloadUrl($option))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertDownload("video-{$video->getKey()}.png");

        Storage::disk('local')->put("thumbnails/{$video->getKey()}/options/x.gif", 'GIF89a');
        $gif = Asset::query()->create([
            'video_id' => $video->getKey(), 'type' => AssetType::Thumbnail, 'scene_key' => null, 'disk' => 'local',
            'path' => "thumbnails/{$video->getKey()}/options/x.gif", 'meta' => ['kind' => 'option', 'layout' => 'left'],
            'checksum' => 'x', 'input_hash' => null,
        ]);

        $this->get(AssetMediaController::url($gif))->assertNotFound();
        $this->get(AssetMediaController::downloadUrl($gif))->assertNotFound();
    });
});

describe('T15b panel', function (): void {
    it('«Editar texto» opens with the pending edited text after its composition failed', function (): void {
        $video = panelThumbVideo();
        $step = panelThumbStep($video);
        Bus::fake();
        app(ThumbnailProduction::class)->editText($step, 'Freio secreto');
        // Its composition ended without storing options (lock released): the text is still pending.
        ThumbnailFakes::composeEnded((string) $step->getKey());

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->mountAction(thumbAction('editThumbnailText'))
            ->assertSchemaStateSet(['text' => 'Freio secreto']);
    });
});
