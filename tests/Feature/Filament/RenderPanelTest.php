<?php

declare(strict_types=1);

use App\Domain\Render\RenderProduction;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\Renderer;
use App\Filament\Resources\Videos\Pages\ViewVideo;
use App\Http\Controllers\AssetMediaController;
use App\Jobs\Render\RenderScene;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\User;
use App\Models\Video;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\AudioFakes;
use Tests\Support\RenderFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    RenderFakes::configure();
    RenderFakes::fakeService();
    // The video page shows the ElevenLabs credits.
    config()->set('services.elevenlabs.key', 'sk_test_t14c_render_panel');
    AudioFakes::fakeApi();
    $this->actingAs(User::factory()->create());
});

/**
 * A final render asset of the video on the faked disk.
 *
 * @param  array<string, mixed>  $meta
 */
function finalRender(Video $video, array $meta = []): Asset
{
    $step = RenderFakes::doneStep($video, PipelineStepName::Render, null);

    return RenderFakes::asset($video, $step, AssetType::Render, null, "renders/{$video->getKey()}/final/01jfinal.mp4", str_repeat('M', 2_000), [
        'kind' => 'final', 'duration_ms' => 5_700, 'size_bytes' => 2_000, 'frames' => 171,
        'loudness' => ['integrated' => -14.04, 'true_peak' => -1.52, 'lra' => 6.2],
        'normalization_type' => 'linear',
        'warnings' => ['Pico verdadeiro acima do alvo <b>'],
        'video' => ['codec' => 'h264', 'profile' => 'High', 'width' => 1920, 'height' => 1080, 'fps' => 30, 'gop' => 15],
        ...$meta,
    ]);
}

describe('«Renderizar»', function (): void {
    it('is enabled when every step is done and the renderer answers, and shows the plan', function (): void {
        $video = RenderFakes::readyVideo();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertActionEnabled('render')
            ->mountAction('render')
            ->assertMountedActionModalSee('6 no total')
            ->assertMountedActionModalSee('6 (0:06 de vídeo)')
            ->assertMountedActionModalSee('Reaproveitadas (sem render)')
            ->assertMountedActionModalSee('~0 min 12 s')
            ->assertMountedActionModalSee('ao menos 10 GB livres')
            ->assertMountedActionModalSee('nenhum (o render roda na máquina local)');
    });

    it('counts the reused scenes in the modal', function (): void {
        $video = RenderFakes::readyVideo();
        $planned = app(RenderProduction::class)->plan($video)->scenes;
        $step = RenderFakes::doneStep($video, PipelineStepName::Render, 's002');
        RenderFakes::asset($video, $step, AssetType::Render, 's002', 'renders/x/scene.mp4', 'MP4', ['kind' => 'scene', 'frames' => 30])
            ->forceFill(['input_hash' => $planned[1]->inputHash])->save();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->mountAction('render')
            ->assertMountedActionModalSee('5 (0:05 de vídeo)');
    });

    it('is disabled, with the reason, while steps are missing or for a Remotion video', function (): void {
        $video = RenderFakes::readyVideo();
        PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Captions)->update(['status' => PipelineStepStatus::Pending->value]);

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertActionDisabled('render');
        expect(app(RenderProduction::class)->blockers($video))->toBe(['Ainda há etapas por concluir: legendas (1 de 1).']);

        $remotion = RenderFakes::readyVideo();
        $remotion->forceFill(['renderer' => Renderer::Remotion])->save();

        Livewire::test(ViewVideo::class, ['record' => $remotion->getKey()])
            ->assertActionDisabled('render');
        expect(app(RenderProduction::class)->blockers($remotion))
            ->toBe(['Remotion chega na T16: por enquanto só o HyperFrames renderiza. Troque o renderizador do canal ou o «renderer» do roteiro.']);
    });

    it('is disabled when the renderer is down or the token is missing', function (): void {
        RenderFakes::fakeService(healthy: false);
        $video = RenderFakes::readyVideo();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertActionDisabled('render');

        config()->set('services.renderer.token', '');
        Cache::forget(RenderProduction::HEALTH_CACHE_KEY);

        expect(app(RenderProduction::class)->blockers($video))->toBe(['RENDERER_TOKEN não está configurado no .env.']);
    });

    it('creates the render steps and queues the scenes', function (): void {
        Bus::fake();
        $video = RenderFakes::readyVideo();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->callAction('render')
            ->assertNotified('Render na fila');

        expect(PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Render)->count())->toBe(7);
        Bus::assertDispatchedTimes(RenderScene::class, 6);
    });

    it('says «Renderizar de novo» once there is a final video', function (): void {
        $video = RenderFakes::readyVideo();
        finalRender($video);

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertActionHasLabel('render', 'Renderizar de novo');
    });
});

describe('render section', function (): void {
    it('shows the final player, duration, size, loudness, warnings and the download link', function (): void {
        $video = RenderFakes::readyVideo();
        $final = finalRender($video);

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertSee('<video controls', false)
            ->assertSee(AssetMediaController::url($final), false)
            ->assertSee(AssetMediaController::downloadUrl($final), false)
            ->assertSee('I -14,0 LUFS · TP -1,5 dBTP · LRA 6,2 LU · normalização linear')
            ->assertSee('h264 High · 1920×1080 · 30 fps · GOP 15')
            ->assertSee('Pico verdadeiro acima do alvo &lt;b&gt;', false)
            ->assertSee('2 KB')
            ->assertSee('0:06')
            ->assertDontSee($final->path);
    });

    it('lists each scene\'s render status and the assembly error', function (): void {
        $video = RenderFakes::readyVideo();
        PipelineStep::query()->create(['video_id' => $video->getKey(), 'step' => PipelineStepName::Render, 'scene_key' => 's002', 'status' => PipelineStepStatus::Failed, 'attempts' => 1, 'error' => 'Render da cena s002 falhou no renderer: boom']);
        PipelineStep::query()->create(['video_id' => $video->getKey(), 'step' => PipelineStepName::Render, 'scene_key' => null, 'status' => PipelineStepStatus::Failed, 'attempts' => 1, 'error' => 'Montagem do vídeo final falhou no renderer: frame_mismatch']);

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertSee('Cenas do render')
            ->assertSee('Render da cena s002 falhou no renderer: boom')
            ->assertSee('Montagem do vídeo final falhou no renderer: frame_mismatch')
            ->assertSee('Ainda não renderizado');
    });
});

describe('media route for the final video', function (): void {
    it('serves the final render as video/mp4 with Range support and as a download', function (): void {
        $final = finalRender(RenderFakes::readyVideo());

        $this->get(AssetMediaController::url($final))
            ->assertOk()
            ->assertHeader('Content-Type', 'video/mp4')
            ->assertHeader('Accept-Ranges', 'bytes');

        $this->get(AssetMediaController::url($final), ['Range' => 'bytes=0-99'])
            ->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-99/2000');

        $download = $this->get(AssetMediaController::downloadUrl($final))->assertOk();
        expect((string) $download->headers->get('Content-Disposition'))->toContain('attachment')
            ->and((string) $download->headers->get('Content-Disposition'))->toContain("video-{$final->video_id}.mp4");
    });

    it('does not serve scene renders, and needs a signed-in user', function (): void {
        $video = RenderFakes::readyVideo();
        $step = RenderFakes::doneStep($video, PipelineStepName::Render, 's001');
        $scene = RenderFakes::asset($video, $step, AssetType::Render, 's001', 'renders/x/scene.mp4', 'MP4', ['kind' => 'scene']);
        $final = finalRender($video);

        $this->get(AssetMediaController::url($scene))->assertNotFound();

        auth()->logout();
        $this->get(AssetMediaController::url($final))->assertRedirect();
    });

    it('answers 404 when the final file is gone', function (): void {
        $final = finalRender(RenderFakes::readyVideo());
        Storage::disk('local')->delete($final->path);

        $this->get(AssetMediaController::url($final))->assertNotFound();
    });
});
