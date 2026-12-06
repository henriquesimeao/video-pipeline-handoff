<?php

declare(strict_types=1);

use App\Domain\Visuals\VisualProduction;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Filament\Resources\Videos\Pages\ViewVideo;
use App\Filament\Resources\Videos\RelationManagers\StepsRelationManager;
use App\Filament\Resources\Videos\Support\VideoFigures;
use App\Http\Controllers\AssetMediaController;
use App\Models\PipelineStep;
use App\Models\User;
use App\Models\Video;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\CharacterFixtures;
use Tests\Support\ClipFakes;
use Tests\Support\RenderFakes;
use Tests\Support\VisualFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config()->set('services.gemini.key', 'AIza-test-character-panel');
    config()->set('pipeline.visuals.thinking_level', null);
    VisualFakes::prices();
    RenderFakes::configure();
    VisualFakes::fakeApi();
    $this->actingAs(User::factory()->create());

    $this->character = CharacterFixtures::readyReferenceCharacter(['name' => 'Professor Cogwick']);
    $this->clip = ClipFakes::clip($this->character, ['E1', 'G1'], 2_000, label: 'C01 cabo');
    $this->other = ClipFakes::clip($this->character, [], 3_000, label: 'C02 aceno');
    $this->video = VisualFakes::video(ClipFakes::revision($this->character));
    ClipFakes::audio($this->video);
    app(VisualProduction::class)->start($this->video);
});

function t18aPanelStep(Video $video, string $sceneId): PipelineStep
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Visual)->where('scene_key', $sceneId)->sole();
}

describe('character scenes on the video page (decision 104)', function (): void {
    it('previews the clip with a muted player through the media route', function (): void {
        $asset = ClipFakes::visualOf($this->video, 's001');

        expect(VideoFigures::image($asset))->toContain('<video controls muted')
            ->and(VideoFigures::image($asset))->toContain(e(AssetMediaController::url($asset)))
            ->and(VideoFigures::image($asset))->not->toContain('characters/');

        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $this->video, 'pageClass' => ViewVideo::class])
            ->assertSee(e(AssetMediaController::url($asset)), false)
            ->assertActionVisible(TestAction::make('swapClip')->table(t18aPanelStep($this->video, 's001')))
            ->assertActionVisible(TestAction::make('useImage')->table(t18aPanelStep($this->video, 's001')))
            ->assertActionHidden(TestAction::make('redoImage')->table(t18aPanelStep($this->video, 's001')))
            // s006 (code E2) has no matching clip: it shows its image, which can be redone.
            ->assertActionHidden(TestAction::make('useImage')->table(t18aPanelStep($this->video, 's006')))
            ->assertActionVisible(TestAction::make('redoImage')->table(t18aPanelStep($this->video, 's006')))
            // Image scenes have no clip actions.
            ->assertActionHidden(TestAction::make('swapClip')->table(t18aPanelStep($this->video, 's003')));
    });

    it('«Trocar clipe» picks any clip of the bank as a manual choice', function (): void {
        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $this->video, 'pageClass' => ViewVideo::class])
            ->callAction(TestAction::make('swapClip')->table(t18aPanelStep($this->video, 's001')), ['clip_id' => $this->other->getKey()])
            ->assertHasNoActionErrors()
            ->assertNotified('Clipe da cena s001 trocado');

        expect(ClipFakes::visualOf($this->video, 's001')?->meta)->toMatchArray(['clip_id' => $this->other->getKey(), 'manual' => true]);
    });

    it('«Usar imagem» queues the reference image of the scene', function (): void {
        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $this->video, 'pageClass' => ViewVideo::class])
            ->callAction(TestAction::make('useImage')->table(t18aPanelStep($this->video, 's001')))
            ->assertNotified('Imagem da cena s001 na fila');

        expect(ClipFakes::visualOf($this->video, 's001')?->meta)->toMatchArray(['kind' => 'image', 'manual' => true])
            ->and(t18aPanelStep($this->video, 's001')->status)->toBe(PipelineStepStatus::Done);
    });

    it('streams the clip asset as video with HTTP Range, and needs the login', function (): void {
        $asset = ClipFakes::visualOf($this->video, 's001');

        $this->get(AssetMediaController::url($asset), ['Range' => 'bytes=0-1'])
            ->assertStatus(206)
            ->assertHeader('Content-Type', 'video/mp4');

        auth()->logout();
        $this->get(AssetMediaController::url($asset))->assertRedirect();
    });

    it('does not serve a video file as a scene image when it is not a clip', function (): void {
        $asset = ClipFakes::visualOf($this->video, 's001');
        $asset?->forceFill(['meta' => ['kind' => 'image']])->save();

        $this->get(AssetMediaController::url($asset))->assertNotFound();
    });
});
