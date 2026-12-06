<?php

declare(strict_types=1);

use App\Domain\Render\HyperFramesTemplates;
use App\Domain\Render\PlannedScene;
use App\Domain\Render\SceneCompositionWriter;
use App\Domain\Render\ScenePlanException;
use App\Domain\Render\ScenePlanner;
use App\Enums\AssetType;
use App\Models\Asset;
use App\Models\Video;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RenderFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    RenderFakes::configure();
});

function planner(): ScenePlanner
{
    return app(ScenePlanner::class);
}

/**
 * @return array<string, PlannedScene>
 */
function planById(Video $video): array
{
    $byId = [];
    foreach (planner()->plan($video) as $scene) {
        $byId[$scene->sceneId] = $scene;
    }

    return $byId;
}

describe('ScenePlanner', function (): void {
    it('plans every scene in script order with the frame-aligned timing', function (): void {
        $plan = planner()->plan(RenderFakes::readyVideo());

        expect(array_map(fn (PlannedScene $scene): string => $scene->sceneId, $plan))->toBe(['s001', 's002', 's003', 's004', 's005', 's006'])
            ->and(array_map(fn (PlannedScene $scene): int => $scene->frames(), $plan))->toBe([26, 30, 30, 30, 30, 25])
            ->and($plan[0]->variables['duration_s'])->toBe(0.866667)
            ->and($plan[0]->variables['fade_in_ms'])->toBe(0)
            ->and($plan[0]->variables['fade_out_ms'])->toBe(350)
            ->and($plan[2]->variables['fade_in_ms'])->toBe(150)
            ->and($plan[5]->variables['fade_out_ms'])->toBe(400);
    });

    it('uses the pause rule of the audio and the real scene durations', function (): void {
        $plan = planner()->plan(RenderFakes::readyVideo([4_210, 3_100, 2_050, 5_000, 1_234, 6_789]));
        $narrationMs = 4_210 + 3_100 + 2_050 + 5_000 + 1_234 + 6_789 + 700 + 300 + 700 + 300 + 700;

        expect(array_sum(array_map(fn (PlannedScene $scene): int => $scene->frames(), $plan)))->toBe(intdiv($narrationMs * 30 + 500, 1000))
            ->and($plan[1]->timing->audioStartMs)->toBe(4_910)
            ->and($plan[1]->timing->startMs)->toBe(4_560.0);
    });

    it('chooses the template and variables of each visual type', function (): void {
        $scenes = planById(RenderFakes::readyVideo(channel: ['name' => 'Engenharia Curiosa']));

        expect($scenes['s001']->template)->toBe('narrator_card')
            ->and($scenes['s001']->variables['channel_name'])->toBe('Engenharia Curiosa')
            ->and($scenes['s006']->template)->toBe('narrator_card')
            ->and($scenes['s002']->template)->toBe('timeline')
            ->and($scenes['s002']->variables['year'])->toBe('1850s')
            ->and($scenes['s002']->variables['label'])->toBe('Otis demonstrates the safety brake')
            ->and($scenes['s003']->template)->toBe('labeled_diagram')
            ->and($scenes['s003']->variables['image'])->toBe('media/image.jpg')
            ->and($scenes['s003']->variables['title'])->toBe('Safety brake')
            ->and($scenes['s003']->variables['highlight_label'])->toBe('Rail teeth')
            ->and($scenes['s003']->variables['on_screen_text'])->toBe('No tension on the rope = brakes lock')
            ->and($scenes['s005']->template)->toBe('image_motion')
            ->and($scenes['s005']->variables['image'])->toBe('media/image.jpg')
            ->and($scenes['s005']->variables['motion'])->toBe(ScenePlanner::motion('s005'))
            ->and(array_keys($scenes['s005']->media))->toBe(['media/image.jpg'])
            ->and($scenes['s001']->media)->toBe([])
            ->and($scenes['s002'])->not->toHaveKey('on_screen_text');
    });

    it('sends the channel colours and fonts, the section and the background as fade colour', function (): void {
        $scenes = planById(RenderFakes::readyVideo(channel: ['style' => [
            'colors' => ['primary' => '#FF0000', 'background' => '#101010', 'text' => 'white'],
            'fonts' => ['heading' => 'Noto Sans', 'body' => 'Inter; } body { color: red'],
        ]]));

        expect($scenes['s002']->variables)->toMatchArray([
            'color_primary' => '#ff0000',
            'color_background' => '#101010',
            'color_text' => '#f8fafc',
            'fade_color' => '#101010',
            'font_heading' => 'Noto Sans',
            'font_body' => 'Inter',
            'section' => 'The safety brake',
        ])->and($scenes['s002']->variables)->not->toHaveKey('logo');
    });

    it('copies the channel logo when the style has one, and refuses a missing one', function (): void {
        Storage::disk('local')->put('channels/logo.png', 'PNG-logo');
        $scenes = planById(RenderFakes::readyVideo(channel: ['style' => ['logo' => 'channels/logo.png']]));

        expect($scenes['s001']->variables['logo'])->toBe('media/logo.png')
            ->and($scenes['s001']->media['media/logo.png'])->toBe(['disk' => 'local', 'path' => 'channels/logo.png', 'checksum' => hash('sha256', 'PNG-logo')]);

        planner()->plan(RenderFakes::readyVideo(channel: ['style' => ['logo' => ['path' => 'channels/missing.png']]]));
    })->throws(ScenePlanException::class, 'Logo do canal: o arquivo «channels/missing.png» não está no disco «local».');

    it('refuses a logo path that leaves the disk', function (): void {
        planner()->plan(RenderFakes::readyVideo(channel: ['style' => ['logo' => '../.env.png']]));
    })->throws(ScenePlanException::class, 'Logo do canal: «../.env.png» não é um arquivo de imagem válido');

    it('refuses a template key without a HyperFrames folder', function (): void {
        $video = RenderFakes::readyVideo(payload: function (array $payload): array {
            $payload['scenes'][1]['visual'] = ['type' => 'template', 'template' => 'bar_chart', 'params' => ['values' => '1,2']];

            return $payload;
        });

        planner()->plan($video);
    })->throws(ScenePlanException::class, 'Template sem implementação no HyperFrames: bar_chart');

    it('passes the scalar params of another template that has a folder', function (): void {
        $templates = RenderFakes::templates();
        File::copyDirectory("{$templates}/timeline", "{$templates}/quote_card");
        $video = RenderFakes::readyVideo(payload: function (array $payload): array {
            $payload['scenes'][1]['visual'] = ['type' => 'template', 'template' => 'quote_card', 'params' => ['quote' => 'Safety first', 'size' => 3, 'nested' => ['x' => 1]]];

            return $payload;
        });

        $scene = planById($video)['s002'];

        expect($scene->template)->toBe('quote_card')
            ->and($scene->variables)->toMatchArray(['quote' => 'Safety first', 'size' => 3])
            ->and($scene->variables)->not->toHaveKey('nested');
        RenderFakes::removeTemplates($templates);
    });

    it('fails when an image scene has no image asset', function (): void {
        $video = RenderFakes::readyVideo();
        Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Visual)->where('scene_key', 's005')->delete();

        planner()->plan($video);
    })->throws(ScenePlanException::class, 'A cena s005 não tem imagem gerada');

    it('fails when the image file is gone from the disk', function (): void {
        $video = RenderFakes::readyVideo();
        $asset = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Visual)->where('scene_key', 's003')->sole();
        Storage::disk('local')->delete($asset->path);

        planner()->plan($video);
    })->throws(ScenePlanException::class, 'A cena s003 não tem imagem gerada');

    it('fails when a scene has no audio', function (): void {
        $video = RenderFakes::readyVideo();
        Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Audio)->where('scene_key', 's004')->delete();

        planner()->plan($video);
    })->throws(ScenePlanException::class, 'A cena s004 ainda não tem áudio');

    it('does not plan Shorts before Phase 5', function (): void {
        $video = RenderFakes::readyVideo();
        $video->forceFill(['kind' => 'short', 'short_key' => 'sh01'])->save();

        planner()->plan($video);
    })->throws(ScenePlanException::class, 'Fase 5');

    it('keeps the input hash stable and changes it with each input', function (): void {
        $video = RenderFakes::readyVideo();
        $before = planById($video);

        expect(planById($video)['s003']->inputHash)->toBe($before['s003']->inputHash);

        // A new image for s003: only s003 changes.
        $image = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Visual)->where('scene_key', 's003')->sole();
        Storage::disk('local')->put($image->path, 'other bytes');
        $image->forceFill(['checksum' => hash('sha256', 'other bytes')])->save();
        $afterImage = planById($video);

        // A longer s001 audio: s001 gets more frames (new render); s002 only moves later with the same 30 frames, so
        // its render is the same (same hash, reused).
        $audio = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Audio)->where('scene_key', 's001')->sole();
        $audio->forceFill(['meta' => [...$audio->meta, 'duration_ms' => 900]])->save();
        $afterAudio = planById($video);

        expect($afterImage['s003']->inputHash)->not->toBe($before['s003']->inputHash)
            ->and($afterImage['s004']->inputHash)->toBe($before['s004']->inputHash)
            ->and($afterAudio['s001']->frames())->toBe(38)
            ->and($afterAudio['s001']->inputHash)->not->toBe($afterImage['s001']->inputHash)
            ->and($afterAudio['s002']->timing->startFrame)->toBe(38)
            ->and($afterAudio['s002']->inputHash)->toBe($afterImage['s002']->inputHash);
    });

    it('changes the hash when the template files change or the channel changes', function (): void {
        $templates = RenderFakes::templates();
        $video = RenderFakes::readyVideo();
        $before = planById($video)['s002']->inputHash;

        File::append("{$templates}/_shared/scene.css", "\n/* new */");
        app()->forgetInstance(HyperFramesTemplates::class);
        $afterTemplate = planById($video)['s002']->inputHash;

        $other = RenderFakes::readyVideo();

        expect($afterTemplate)->not->toBe($before)
            ->and(planById($other)['s002']->inputHash)->not->toBe($afterTemplate);
        RenderFakes::removeTemplates($templates);
    });
});

describe('SceneCompositionWriter', function (): void {
    it('copies the template, _shared and the media, and writes the one data-duration', function (): void {
        $video = RenderFakes::readyVideo();
        $scene = planById($video)['s001'];

        $composition = app(SceneCompositionWriter::class)->write((string) $video->getKey(), $scene, 'scene-test');
        $dir = "renders/{$video->getKey()}/scenes/s001/{$scene->inputHash}/composition";
        $html = (string) Storage::disk('local')->get("{$dir}/index.html");

        expect($composition->compositionDir)->toBe($dir)
            ->and($composition->output)->toBe("renders/{$video->getKey()}/scenes/s001/{$scene->inputHash}/scene.mp4")
            ->and($composition->id)->toBe('scene-test')
            ->and($composition->frames)->toBe(26)
            ->and(RenderFakes::filesUnder($dir))->toBe(['_shared/scene.css', '_shared/scene.js', 'index.html'])
            ->and(substr_count($html, 'data-duration='))->toBe(1)
            ->and($html)->toContain('data-duration="0.866667"')
            ->and(RenderFakes::filesUnder("renders/{$video->getKey()}/scenes/s001/{$scene->inputHash}"))->toBe([
                'composition/_shared/scene.css', 'composition/_shared/scene.js', 'composition/index.html',
            ]);
    });

    it('copies the scene image as media/image.<ext>', function (): void {
        $video = RenderFakes::readyVideo();
        $scene = planById($video)['s005'];
        $image = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Visual)->where('scene_key', 's005')->sole();

        $composition = app(SceneCompositionWriter::class)->write((string) $video->getKey(), $scene, 'scene-test');

        expect(Storage::disk('local')->get("{$composition->compositionDir}/media/image.jpg"))->toBe(Storage::disk('local')->get($image->path));
    });

    it('keeps an existing composition of the same hash untouched', function (): void {
        $video = RenderFakes::readyVideo();
        $scene = planById($video)['s001'];
        $writer = app(SceneCompositionWriter::class);
        $composition = $writer->write((string) $video->getKey(), $scene, 'scene-test');
        Storage::disk('local')->put("{$composition->compositionDir}/index.html", 'kept');

        $writer->write((string) $video->getKey(), $scene, 'scene-test');

        expect(Storage::disk('local')->get("{$composition->compositionDir}/index.html"))->toBe('kept');
    });

    it('never copies dot files, _vendor or symbolic links', function (): void {
        $templates = RenderFakes::templates();
        File::put("{$templates}/timeline/landscape/.DS_Store", 'x');
        File::ensureDirectoryExists("{$templates}/timeline/landscape/_vendor");
        File::put("{$templates}/timeline/landscape/_vendor/gsap.min.js", 'x');
        symlink('/etc/hostname', "{$templates}/_shared/link.txt");
        $video = RenderFakes::readyVideo();
        $scene = planById($video)['s002'];

        $composition = app(SceneCompositionWriter::class)->write((string) $video->getKey(), $scene, 'scene-test');

        expect(RenderFakes::filesUnder($composition->compositionDir))->toBe(['_shared/scene.css', '_shared/scene.js', 'index.html']);
        RenderFakes::removeTemplates($templates);
    });

    it('refuses a template without exactly one data-duration, leaving nothing behind', function (string $html, int $found): void {
        $templates = RenderFakes::templates();
        File::put("{$templates}/timeline/landscape/index.html", $html);
        $video = RenderFakes::readyVideo();
        $scene = planById($video)['s002'];

        try {
            app(SceneCompositionWriter::class)->write((string) $video->getKey(), $scene, 'scene-test');
            $this->fail('No exception.');
        } catch (ScenePlanException $exception) {
            expect($exception->getMessage())->toBe("O template timeline precisa ter exatamente um atributo data-duration (encontrado(s): {$found}).")
                ->and(RenderFakes::filesUnder("renders/{$video->getKey()}"))->toBe([]);
        } finally {
            RenderFakes::removeTemplates($templates);
        }
    })->with([
        'none' => ['<div id="root"></div>', 0],
        'two' => ['<div id="root" data-duration="5"><div data-duration="2"></div></div>', 2],
    ]);
});
