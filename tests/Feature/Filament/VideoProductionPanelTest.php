<?php

declare(strict_types=1);

use App\Domain\Audio\PauseReason;
use App\Domain\Music\MusicGenerator;
use App\Domain\Production\VideoProduction;
use App\Domain\Seo\SeoWarning;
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
use App\Jobs\Visuals\GenerateSceneImage;
use App\Jobs\Visuals\GenerateThumbnailArt;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\ScriptRevision;
use App\Models\User;
use App\Models\Video;
use Filament\Actions\Testing\TestAction;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\AudioFakes;
use Tests\Support\MusicFakes;
use Tests\Support\VisualFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    Event::fake([VideoAudioCompleted::class]);
    config()->set('services.elevenlabs.key', 'sk_test_t14b_panel');
    config()->set('services.gemini.key', 'AIza-test-t14b-panel');
    AudioFakes::price();
    MusicFakes::price();
    VisualFakes::price();
    AudioFakes::fakeApi();
    $this->actingAs(User::factory()->create());
});

/**
 * The contract example (s005 `stock`) with s003 `ai_image` and s004 `ai_video`, optionally without `music`.
 */
function panelRevision(bool $withMusic = true): ScriptRevision
{
    return AudioFakes::revision(payload: function (array $payload) use ($withMusic): array {
        foreach ($payload['scenes'] as $index => $scene) {
            $payload['scenes'][$index]['visual'] = match ($scene['scene_id']) {
                's003' => ['type' => 'ai_image', 'prompt' => VisualFakes::AI_IMAGE_PROMPT],
                's004' => ['type' => 'ai_video', 'prompt' => VisualFakes::AI_VIDEO_PROMPT],
                default => $scene['visual'],
            };
        }

        if (! $withMusic) {
            unset($payload['music']);
        }

        return $payload;
    });
}

/**
 * A video started from the panel's service with the bus faked (nothing runs).
 */
function panelVideo(bool $withMusic = true): Video
{
    Bus::fake();

    return app(VideoProduction::class)->start(panelRevision($withMusic));
}

function panelStep(Video $video, PipelineStepName $name, ?string $sceneKey = null): PipelineStep
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('step', $name)->where('scene_key', $sceneKey)->sole();
}

/**
 * Marks a step done with a media file of `$type` on disk (an image or a track), as its job would.
 *
 * @param  array<string, mixed>  $meta
 */
function panelMedia(PipelineStep $step, AssetType $type, string $extension, string $bytes, array $meta = []): Asset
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
        'meta' => ['reused_from_asset_id' => null, ...$meta],
        'checksum' => hash('sha256', $bytes),
        'input_hash' => hash('sha256', $path),
    ]);
}

function stepsTable(Video $video): Testable
{
    return Livewire::test(StepsRelationManager::class, ['ownerRecord' => $video, 'pageClass' => ViewVideo::class]);
}

describe('«Produzir»', function (): void {
    it('shows audio, images, track and the total against the channel budget', function (): void {
        $revision = panelRevision();
        $summary = app(VideoProduction::class)->plan($revision);
        $usd = fn (string $amount): string => 'US$ '.str_replace('.', ',', $amount);

        Livewire::test(ViewScript::class, ['record' => $revision->script_id])
            ->assertActionEnabled('produce')
            ->mountAction('produce')
            ->assertMountedActionModalSee('6 (0 com áudio reaproveitado, sem custo)')
            ->assertMountedActionModalSee('4 (0 reaproveitada(s), sem custo)')
            ->assertMountedActionModalSee('Arte da thumbnail (3 layouts, decisão 99)')
            ->assertMountedActionModalSee($usd((string) $summary->imagesEstimateUsd()))
            ->assertMountedActionModalSee('2:30, 2.250 créditos')
            ->assertMountedActionModalSee($usd(MusicFakes::COST))
            ->assertMountedActionModalSee($usd((string) $summary->totalEstimateUsd()))
            ->assertMountedActionModalSee('Orçamento do canal (Longo)')
            ->assertMountedActionModalSee(sprintf('voz %s + trilha 2.250', number_format($summary->audio->credits, 0, ',', '.')))
            ->assertMountedActionModalDontSee('passa do orçamento do canal');
    });

    it('says «sem trilha» for a script without music', function (): void {
        $revision = panelRevision(withMusic: false);

        Livewire::test(ViewScript::class, ['record' => $revision->script_id])
            ->mountAction('produce')
            ->assertMountedActionModalSee('sem trilha (o roteiro não tem «music»)')
            ->assertMountedActionModalSee('trilha 0');
    });

    it('warns when the total passes the channel budget', function (): void {
        $revision = AudioFakes::revision(channel: ['budget_long_usd' => '0.01']);

        Livewire::test(ViewScript::class, ['record' => $revision->script_id])
            ->mountAction('produce')
            ->assertMountedActionModalSee('O total estimado passa do orçamento do canal');
    });

    it('is disabled without GEMINI_API_KEY and creates nothing', function (): void {
        config()->set('services.gemini.key', '');
        Bus::fake();
        $revision = panelRevision();

        Livewire::test(ViewScript::class, ['record' => $revision->script_id])
            ->assertActionDisabled('produce');

        expect(app(VideoProduction::class)->blockers($revision))->toContain('GEMINI_API_KEY não está configurada no .env.')
            ->and(Video::query()->count())->toBe(0);
    });

    it('creates every step type and goes to the video page', function (): void {
        Bus::fake();
        $revision = panelRevision();

        Livewire::test(ViewScript::class, ['record' => $revision->script_id])
            ->callAction('produce')
            ->assertNotified('Produção iniciada');

        $video = Video::query()->sole();
        expect(PipelineStep::query()->where('video_id', $video->getKey())->pluck('step')->map->value->unique()->sort()->values()->all())
            ->toBe(['audio', 'captions', 'music', 'seo', 'thumbnail', 'visual']);
        Bus::assertDispatched(GenerateMusic::class);
        Bus::assertDispatched(GenerateThumbnailArt::class);
        Bus::assertBatched(fn ($batch): bool => $batch->jobs->every(fn (object $job): bool => $job instanceof GenerateSceneImage));
    });
});

describe('steps table', function (): void {
    it('lists every step type with the image preview and the track player', function (): void {
        $video = panelVideo();
        $image = panelMedia(panelStep($video, PipelineStepName::Visual, 's003'), AssetType::Visual, 'jpg', VisualFakes::jpeg(32, 18), ['mime_type' => 'image/jpeg']);
        $track = panelMedia(panelStep($video, PipelineStepName::Music), AssetType::Music, 'mp3', MusicFakes::mp3(), ['length_ms' => 150_000]);

        stepsTable($video)
            ->assertCanSeeTableRecords(PipelineStep::query()->where('video_id', $video->getKey())->get())
            ->assertSee(['Visuais', 'Trilha musical', 'Legendas', 'SEO'])
            ->assertSeeHtml('<img src="'.e(route('filament.admin.media.asset', ['asset' => $image->getKey()])).'"')
            ->assertSeeHtml('<audio controls preload="none" style="max-width: 18rem; height: 2rem" src="'.e(route('filament.admin.media.asset', ['asset' => $track->getKey()])).'"')
            ->assertSee('150,0 s')
            ->assertDontSee($image->path)
            ->assertActionVisible(TestAction::make('redoImage')->table(panelStep($video, PipelineStepName::Visual, 's003')))
            ->assertActionHidden(TestAction::make('retryImage')->table(panelStep($video, PipelineStepName::Visual, 's003')))
            ->assertActionVisible(TestAction::make('redoMusic')->table(panelStep($video, PipelineStepName::Music)))
            ->assertActionHidden(TestAction::make('retryMusic')->table(panelStep($video, PipelineStepName::Music)));
    });

    it('«Refazer imagem» queues the image, or says it is already queued', function (): void {
        $video = panelVideo();
        $step = panelStep($video, PipelineStepName::Visual, 's003');
        panelMedia($step, AssetType::Visual, 'png', VisualFakes::png());

        // The start's job of the step is still queued (its marker is set): refused before anything changes (T14d L1).
        $estimate = $step->refresh()->estimated_cost_usd;
        stepsTable($video)
            ->mountAction(TestAction::make('redoImage')->table($step))
            ->assertMountedActionModalSee('Custo estimado: US$')
            ->callMountedAction()
            ->assertNotified('Já está na fila');

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($step->estimated_cost_usd)->toBe($estimate)
            ->and(SceneImageMarkers::hasRedo((string) $step->getKey()))->toBeFalse();

        SceneImageMarkers::clearQueued((string) $step->getKey());
        Bus::fake();

        stepsTable($video)
            ->callAction(TestAction::make('redoImage')->table($step))
            ->assertNotified('Imagem da cena s003 na fila');

        Bus::assertDispatched(GenerateSceneImage::class, fn (GenerateSceneImage $job): bool => $job->stepId === $step->getKey() && $job->force);
    });

    it('«Tentar de novo» on a failed image queues it, or says it is already queued', function (): void {
        $video = panelVideo();
        $step = panelStep($video, PipelineStepName::Visual, 's004');
        $step->forceFill(['status' => PipelineStepStatus::Failed, 'error' => 'Recusada.'])->save();

        stepsTable($video)
            ->assertActionVisible(TestAction::make('retryImage')->table($step))
            ->callAction(TestAction::make('retryImage')->table($step))
            ->assertNotified('Já está na fila');

        $step->refresh()->forceFill(['status' => PipelineStepStatus::Failed])->save();
        SceneImageMarkers::clearQueued((string) $step->getKey());

        stepsTable($video)
            ->callAction(TestAction::make('retryImage')->table($step))
            ->assertNotified('Imagem da cena s004 na fila');
    });

    it('«Refazer trilha» generates a new track, never reused, and says when it is already queued', function (): void {
        $video = panelVideo();
        $step = panelStep($video, PipelineStepName::Music);
        $old = panelMedia($step, AssetType::Music, 'mp3', MusicFakes::mp3('old'), ['length_ms' => 150_000]);

        // The unique lock of the start's dispatch is still held: already queued, nothing changes.
        stepsTable($video)
            ->callAction(TestAction::make('redoMusic')->table($step))
            ->assertNotified('Já está na fila');
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done);

        (new UniqueLock(app(Repository::class)))->release(new GenerateMusic((string) $step->getKey()));
        MusicFakes::fakeApi();
        // The real bus from now on (sync queue): the redo runs at once.
        Bus::swap(Bus::getFacadeRoot()->dispatcher);

        stepsTable($video)
            ->mountAction(TestAction::make('redoMusic')->table($step))
            ->assertMountedActionModalSee('Custo estimado: US$ '.str_replace('.', ',', MusicFakes::COST))
            ->callMountedAction()
            ->assertNotified('Trilha na fila');

        $new = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Music)->sole();
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($new->getKey())->not->toBe($old->getKey())
            ->and(MusicFakes::musicRequests())->toHaveCount(1)
            ->and(MusicGenerator::hasRedo($step))->toBeFalse();
    });

    it('«Tentar de novo» on a failed track queues it', function (): void {
        $video = panelVideo();
        $step = panelStep($video, PipelineStepName::Music);
        $step->forceFill(['status' => PipelineStepStatus::Failed, 'error' => 'Falhou.'])->save();
        (new UniqueLock(app(Repository::class)))->release(new GenerateMusic((string) $step->getKey()));

        stepsTable($video)
            ->assertActionVisible(TestAction::make('retryMusic')->table($step))
            ->callAction(TestAction::make('retryMusic')->table($step))
            ->assertNotified('Trilha na fila');

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Pending);
        Bus::assertDispatched(GenerateMusic::class, fn (GenerateMusic $job): bool => $job->stepId === $step->getKey() && ! $job->force);
    });
});

describe('media route', function (): void {
    it('serves an image asset as an image, with Range support, never the disk path', function (string $extension, string $type): void {
        $video = panelVideo();
        $bytes = $extension === 'png' ? VisualFakes::png() : VisualFakes::jpeg();
        $asset = panelMedia(panelStep($video, PipelineStepName::Visual, 's003'), AssetType::Visual, $extension, $bytes);
        $url = route('filament.admin.media.asset', ['asset' => $asset->getKey()]);

        expect($url)->not->toContain('images/');

        $this->get($url)->assertOk()->assertHeader('Content-Type', $type)->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get($url, ['Range' => 'bytes=0-9'])->assertStatus(206)->assertHeader('Content-Length', '10');
    })->with([
        'jpeg' => ['jpg', 'image/jpeg'],
        'png' => ['png', 'image/png'],
    ]);

    it('serves the track as MP3', function (): void {
        $video = panelVideo();
        $asset = panelMedia(panelStep($video, PipelineStepName::Music), AssetType::Music, 'mp3', MusicFakes::mp3());

        $this->get(route('filament.admin.media.asset', ['asset' => $asset->getKey()]))->assertOk()->assertHeader('Content-Type', 'audio/mpeg');
    });

    it('requires the panel login', function (): void {
        $video = panelVideo();
        $asset = panelMedia(panelStep($video, PipelineStepName::Visual, 's003'), AssetType::Visual, 'jpg', VisualFakes::jpeg());
        auth()->logout();

        $this->get(route('filament.admin.media.asset', ['asset' => $asset->getKey()]))->assertRedirect();
    });

    it('answers 404 for other asset types, other image formats and missing files', function (): void {
        $video = panelVideo();
        $caption = Asset::factory()->create(['video_id' => $video->getKey(), 'type' => AssetType::Caption, 'scene_key' => null, 'path' => 'videos/x/captions/captions.srt']);
        Storage::disk('local')->put($caption->path, "1\n00:00:00,000 --> 00:00:01,000\nHi\n");
        $gif = panelMedia(panelStep($video, PipelineStepName::Visual, 's003'), AssetType::Visual, 'gif', 'GIF89a');
        $missing = panelMedia(panelStep($video, PipelineStepName::Visual, 's004'), AssetType::Visual, 'jpg', VisualFakes::jpeg());
        Storage::disk('local')->delete($missing->path);

        foreach ([$caption, $gif, $missing] as $asset) {
            $this->get(route('filament.admin.media.asset', ['asset' => $asset->getKey()]))->assertNotFound();
        }
    });
});

describe('SEO on the video page', function (): void {
    it('shows the SEO with its warnings and counters, and saves the owner\'s edit through VideoSeo::edit()', function (): void {
        $video = panelVideo();
        $video->forceFill(['seo' => [
            'title' => str_repeat('T', 101),
            'description' => "Intro <b>\n\n0:00 Intro\n0:20 Brake\n0:40 Outro",
            'tags' => ['elevators', 'safety brake'],
            VideoSeo::CHAPTERS_BLOCK => "0:00 Intro\n0:20 Brake\n0:40 Outro",
            VideoSeo::WARNINGS => [SeoWarning::TITLE_TOO_LONG, SeoWarning::DESCRIPTION_ANGLE_BRACKETS],
        ]])->save();

        $this->get(VideoResource::getUrl('view', ['record' => $video]))
            ->assertOk()
            ->assertSee(SeoWarning::message(SeoWarning::TITLE_TOO_LONG))
            ->assertSee(SeoWarning::message(SeoWarning::DESCRIPTION_ANGLE_BRACKETS))
            ->assertSee('101 / 100 caracteres')
            ->assertSee('elevators, safety brake')
            ->assertSee('24 / 500 caracteres')
            ->assertSee('Intro &lt;b&gt;', escape: false)
            ->assertDontSee('Intro <b>', escape: false);

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertActionVisible('editSeo')
            ->mountAction('editSeo')
            ->assertSchemaStateSet(['title' => str_repeat('T', 101), 'tags' => ['elevators', 'safety brake']])
            ->setActionData(['title' => ''])
            ->callMountedAction()
            ->assertHasActionErrors(['title' => 'required'])
            ->setActionData(['title' => 'Why elevators almost never fall', 'description' => "New intro\n\n0:00 Intro\n0:20 Brake\n0:40 Outro", 'tags' => ['elevators']])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('SEO salvo');

        $seo = $video->refresh()->seo;
        expect($seo['title'])->toBe('Why elevators almost never fall')
            ->and($seo['tags'])->toBe(['elevators'])
            ->and(VideoSeo::isEdited($seo))->toBeTrue()
            ->and($seo[VideoSeo::WARNINGS])->toBe([]);

        $this->get(VideoResource::getUrl('view', ['record' => $video]))
            ->assertSee('Editado no painel')
            ->assertDontSee(SeoWarning::message(SeoWarning::TITLE_TOO_LONG));
    });

    it('hides «Editar SEO» until the SEO exists', function (): void {
        $video = panelVideo();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])->assertActionHidden('editSeo');
        $this->get(VideoResource::getUrl('view', ['record' => $video]))->assertSee('Ainda não gerado');
    });
});

describe('approvals on the video page', function (): void {
    it('shows «Aprovar novo teto» and «Retomar» when only an image is paused', function (): void {
        $video = panelVideo();
        panelStep($video, PipelineStepName::Visual, 's003')
            ->forceFill(['status' => PipelineStepStatus::Paused, 'error' => PauseReason::Budget->prefix().' x'])->save();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertActionVisible('approveBudget')
            ->assertActionVisible('resume')
            ->assertActionHidden('approveCredits');
    });

    it('shows «Liberar créditos extras» when the track is paused by the quota', function (): void {
        $video = panelVideo();
        panelStep($video, PipelineStepName::Music)
            ->forceFill(['status' => PipelineStepStatus::Paused, 'error' => PauseReason::Quota->prefix().' x'])->save();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertActionVisible('approveCredits')
            ->assertActionHidden('approveBudget');
    });
});
