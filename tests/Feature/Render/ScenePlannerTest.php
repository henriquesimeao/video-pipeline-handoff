<?php

declare(strict_types=1);

use App\Domain\Render\HyperFramesTemplates;
use App\Domain\Render\PlannedScene;
use App\Domain\Render\SceneCompositionWriter;
use App\Domain\Render\ScenePlanException;
use App\Domain\Render\ScenePlanner;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RenderFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    RenderFakes::configure();
    RenderFakes::fakeService();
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
            ->and(array_map(fn (PlannedScene $scene): int => $scene->frames(), $plan))->toBe([26, 30, 30, 30, 30, 55])
            ->and($plan[0]->variables['duration_s'])->toBe(0.866667)
            ->and($plan[0]->variables['fade_in_ms'])->toBe(0)
            ->and($plan[0]->variables['fade_out_ms'])->toBe(350)
            ->and($plan[2]->variables['fade_in_ms'])->toBe(150)
            // The 1 s tail after the last word (pipeline.render.tail_ms): the last fade is min(350, 1000).
            ->and($plan[5]->variables['fade_out_ms'])->toBe(350)
            ->and($plan[5]->variables['duration_s'])->toBe(1.833333);
    });

    it('uses the pause rule of the audio and the real scene durations', function (): void {
        $plan = planner()->plan(RenderFakes::readyVideo([4_210, 3_100, 2_050, 5_000, 1_234, 6_789]));
        $narrationMs = 4_210 + 3_100 + 2_050 + 5_000 + 1_234 + 6_789 + 700 + 300 + 700 + 300 + 700;

        expect(array_sum(array_map(fn (PlannedScene $scene): int => $scene->frames(), $plan)))->toBe(intdiv(($narrationMs + 1_000) * 30 + 500, 1000))
            ->and($plan[1]->timing->audioStartMs)->toBe(4_910)
            ->and($plan[1]->timing->startMs)->toBe(4_560.0);
    });

    it('ends the video tail_ms after the last word', function (): void {
        config()->set('pipeline.render.tail_ms', 200);
        $plan = planner()->plan(RenderFakes::readyVideo());

        // (5700 + 200) ms × 30 / 1000 = 177 frames; the last scene fades out over the 200 ms tail.
        expect(array_sum(array_map(fn (PlannedScene $scene): int => $scene->frames(), $plan)))->toBe(177)
            ->and($plan[5]->timing->endMs)->toBe(5_900.0)
            ->and($plan[5]->variables['fade_out_ms'])->toBe(200);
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

    it('puts the scene render settings and the HyperFrames version in the hash (L4)', function (): void {
        $video = RenderFakes::readyVideo();
        $base = planner()->plan($video)[1]->inputHash;

        expect(planner()->plan($video, RenderFakes::HYPERFRAMES)[1]->inputHash)->toBe($base)
            ->and(planner()->plan($video, '0.10.16')[1]->inputHash)->not->toBe($base);

        config()->set('pipeline.render.scene_video_bitrate', '30M');
        $bitrate = planner()->plan($video)[1]->inputHash;
        config()->set('pipeline.render.scene_video_bitrate', '20M');
        config()->set('pipeline.render.scene_quality', 'standard');
        $quality = planner()->plan($video)[1]->inputHash;

        expect($bitrate)->not->toBe($base)
            ->and($quality)->not->toBe($base)
            ->and($quality)->not->toBe($bitrate);
    });

    it('cannot plan without the renderer\'s HyperFrames version (retryable)', function (): void {
        RenderFakes::fakeService(hyperframes: null);
        $video = RenderFakes::readyVideo();

        try {
            planner()->plan($video);
            $this->fail('No exception.');
        } catch (ScenePlanException $exception) {
            expect($exception->retryable)->toBeTrue()
                ->and($exception->getMessage())->toContain('não informou a versão do HyperFrames');
        }
    });

    it('never lets template params override the common variables (L3)', function (): void {
        $templates = RenderFakes::templates();
        File::copyDirectory("{$templates}/timeline", "{$templates}/quote_card");
        $video = RenderFakes::readyVideo(payload: function (array $payload): array {
            $payload['scenes'][1]['visual'] = ['type' => 'template', 'template' => 'quote_card', 'params' => [
                'quote' => 'Safety first', 'duration_s' => 99, 'fade_in_ms' => 0, 'color_primary' => '#000000', 'section' => 'Other', 'logo' => 'media/x.png',
            ]];

            return $payload;
        });

        $scene = planById($video)['s002'];

        expect($scene->variables)->toMatchArray([
            'quote' => 'Safety first',
            'duration_s' => 1.0,
            'fade_in_ms' => 350,
            'color_primary' => ScenePlanner::DEFAULT_COLORS['primary'],
            'section' => 'The safety brake',
        ])->and($scene->variables)->not->toHaveKey('logo');
        RenderFakes::removeTemplates($templates);
    });

    it('asks to produce again a diagram scene of a video produced without its visual step (L11)', function (): void {
        $video = RenderFakes::readyVideo();
        Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Visual)->where('scene_key', 's004')->delete();
        PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Visual)->where('scene_key', 's004')->delete();

        planner()->plan($video);
    })->throws(ScenePlanException::class, 'A cena s004 (diagrama) não tem etapa de imagem neste vídeo, produzido antes das ilustrações de diagrama: produza o vídeo de novo.');

    it('plans one scene of a long video with a bounded number of queries (M3)', function (): void {
        $count = function (int $scenes): int {
            $video = RenderFakes::readyVideo(array_fill(0, $scenes, 700), payload: function (array $payload) use ($scenes): array {
                $template = $payload['scenes'][4];
                $payload['scenes'] = array_map(static fn (int $i): array => [
                    ...$template,
                    'scene_id' => sprintf('s%03d', $i + 1),
                    'section' => 'Section '.intdiv($i, 10),
                ], range(0, $scenes - 1));
                $payload['shorts'] = [];

                return $payload;
            });
            planner()->planScene($video, 's005');

            $queries = 0;
            DB::listen(function () use (&$queries): void {
                $queries++;
            });
            $scene = planner()->planScene($video, 's005');
            DB::flushQueryLog();

            expect($scene?->sceneId)->toBe('s005');

            return $queries;
        };

        $short = $count(10);
        $long = $count(200);

        expect($long)->toBe($short)
            ->and($long)->toBeLessThanOrEqual(8);
    });

    it('plans every variable the real templates declare, and writes them with one data-duration', function (): void {
        $real = env('RENDERER_TEMPLATES_PATH', '/srv/renderer/templates/hyperframes');
        $real = is_string($real) && is_dir($real) ? $real : base_path('renderer/templates/hyperframes');
        if (! is_dir($real.'/'.HyperFramesTemplates::SHARED)) {
            $this->markTestSkipped('The HyperFrames templates folder is not mounted.');
        }

        config()->set('services.renderer.templates_path', $real);
        Storage::disk('local')->put('channels/logo.png', 'PNG-logo');
        $video = RenderFakes::readyVideo(channel: ['style' => ['logo' => 'channels/logo.png']]);
        $writer = app(SceneCompositionWriter::class);
        $templates = [];

        foreach (planner()->plan($video) as $scene) {
            $html = (string) file_get_contents("{$real}/{$scene->template}/landscape/index.html");
            expect(preg_match("/data-composition-variables='(.*?)'/s", $html, $match))->toBe(1);
            $declared = array_column(json_decode($match[1], true, flags: JSON_THROW_ON_ERROR), 'id');

            expect(array_values(array_diff(array_keys($scene->variables), $declared)))->toBe([], "{$scene->template} ({$scene->sceneId})");

            $composition = $writer->write((string) $video->getKey(), $scene, 'scene-real');
            $written = (string) Storage::disk('local')->get("{$composition->compositionDir}/index.html");

            expect(preg_match_all('/\bdata-duration="[^"]*"/', $written))->toBe(1)
                ->and($written)->toContain('data-duration="'.$scene->durationSeconds().'"')
                ->and(Storage::disk('local')->exists("{$composition->compositionDir}/_shared/scene.js"))->toBeTrue()
                ->and(Storage::disk('local')->exists("{$composition->compositionDir}/_shared/scene.css"))->toBeTrue();
            $templates[$scene->template] = true;
        }

        expect(array_keys($templates))->toEqualCanonicalizing(['narrator_card', 'timeline', 'labeled_diagram', 'image_motion']);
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

    it('replaces an incomplete composition folder left by a crash (L9)', function (): void {
        $video = RenderFakes::readyVideo();
        $scene = planById($video)['s001'];
        $dir = SceneCompositionWriter::compositionDir((string) $video->getKey(), $scene);
        Storage::disk('local')->put("{$dir}/_shared/scene.css", 'half');

        $composition = app(SceneCompositionWriter::class)->write((string) $video->getKey(), $scene, 'scene-test');

        expect(RenderFakes::filesUnder($composition->compositionDir))->toBe(['_shared/scene.css', '_shared/scene.js', 'index.html'])
            ->and(Storage::disk('local')->get("{$dir}/_shared/scene.css"))->not->toBe('half')
            ->and(RenderFakes::filesUnder(SceneCompositionWriter::baseDir((string) $video->getKey(), $scene)))->toBe([
                'composition/_shared/scene.css', 'composition/_shared/scene.js', 'composition/index.html',
            ]);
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
