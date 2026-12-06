<?php

declare(strict_types=1);

use App\Domain\Render\ScenePlanException;
use App\Domain\Render\ScenePlanner;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Models\Character;
use App\Models\Video;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ClipFakes;
use Tests\Support\RenderFakes;
use Tests\Support\VisualFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    RenderFakes::configure();
    RenderFakes::fakeService();
});

afterEach(function (): void {
    if (isset($this->templates)) {
        RenderFakes::removeTemplates($this->templates);
    }
});

/**
 * The ready example video whose character scenes resolved to: s001 an image drawn from the references, s006 a clip of
 * the bank (decision 104).
 */
function t18aRenderVideo(): Video
{
    $video = RenderFakes::readyVideo();
    $s001 = RenderFakes::doneStep($video, PipelineStepName::Visual, 's001');
    RenderFakes::asset($video, $s001, AssetType::Visual, 's001', "images/s001-{$video->getKey()}.jpg", VisualFakes::jpeg(32, 18), [
        'kind' => 'image', 'manual' => false, 'source_type' => 'character',
    ]);

    $clip = ClipFakes::clip(Character::factory()->reference()->create(), ['E2'], 2_000);
    $s006 = RenderFakes::doneStep($video, PipelineStepName::Visual, 's006');
    $asset = RenderFakes::asset($video, $s006, AssetType::Visual, 's006', $clip->path, (string) Storage::disk('local')->get($clip->path), [
        'kind' => 'clip', 'clip_id' => $clip->getKey(), 'frames' => 48, 'fps' => 24, 'duration_ms' => 2_000,
    ]);
    expect($asset->checksum)->toBe($clip->sha256);

    return $video;
}

/**
 * A copy of the fixture templates with a minimal `character_clip` (T18b implements the real one).
 */
function t18aTemplatesWithClip(): string
{
    $templates = RenderFakes::templates();
    File::ensureDirectoryExists("{$templates}/character_clip/landscape");
    file_put_contents("{$templates}/character_clip/landscape/index.html", <<<'HTML'
        <!doctype html>
        <html data-composition-variables='[{"id":"clip","type":"string"},{"id":"clip_frames","type":"number"},{"id":"clip_fps","type":"number"}]'>
        <body><div data-composition-id="character_clip" data-width="1920" data-height="1080" data-duration="1"></div></body>
        </html>
        HTML);

    return $templates;
}

describe('character scenes in the render plan (decision 104)', function (): void {
    it('fails with the missing character_clip template until T18b brings it', function (): void {
        $video = t18aRenderVideo();

        expect(fn () => app(ScenePlanner::class)->plan($video))
            ->toThrow(ScenePlanException::class, 'Template sem implementação no HyperFrames: character_clip');
    });

    it('maps an image to image_motion, a clip to character_clip, and no visual asset to narrator_card', function (): void {
        $this->templates = t18aTemplatesWithClip();
        $video = t18aRenderVideo();
        $clipAsset = ClipFakes::visualOf($video, 's006');

        $scenes = collect(app(ScenePlanner::class)->plan($video))->keyBy('sceneId');

        expect($scenes['s001']->template)->toBe('image_motion')
            ->and($scenes['s001']->variables['image'])->toBe('media/image.jpg')
            ->and($scenes['s001']->variables['motion'])->toBe(ScenePlanner::motion('s001'))
            ->and($scenes['s006']->template)->toBe('character_clip')
            ->and($scenes['s006']->variables)->toMatchArray(['clip' => 'media/clip.mp4', 'clip_frames' => 48, 'clip_fps' => 24.0])
            ->and($scenes['s006']->media['media/clip.mp4'])->toBe(['disk' => 'local', 'path' => $clipAsset?->path, 'checksum' => $clipAsset?->checksum])
            ->and(app(ScenePlanner::class)->planScene($video, 's006')?->inputHash)->toBe($scenes['s006']->inputHash);

        // The same video without the character scenes' assets: both stay cards.
        $plain = collect(app(ScenePlanner::class)->plan(RenderFakes::readyVideo()))->keyBy('sceneId');
        expect($plain['s001']->template)->toBe('narrator_card')
            ->and($plain['s006']->template)->toBe('narrator_card');
    });

    it('changes the scene hash with the chosen clip, and fails when the clip file is gone', function (): void {
        $this->templates = t18aTemplatesWithClip();
        $video = t18aRenderVideo();
        $before = app(ScenePlanner::class)->planScene($video, 's006')?->inputHash;

        $asset = ClipFakes::visualOf($video, 's006');
        $asset?->forceFill(['checksum' => hash('sha256', 'another clip')])->save();
        expect(app(ScenePlanner::class)->planScene($video, 's006')?->inputHash)->not->toBe($before);

        Storage::disk('local')->delete((string) $asset?->path);
        expect(fn () => app(ScenePlanner::class)->planScene($video, 's006'))
            ->toThrow(ScenePlanException::class, 'A cena s006 não tem imagem gerada');
    });
});
