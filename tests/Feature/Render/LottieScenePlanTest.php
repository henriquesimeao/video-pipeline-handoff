<?php

declare(strict_types=1);

use App\Domain\Render\RendererHealth;
use App\Domain\Render\RendererHealthCheck;
use App\Domain\Render\SceneCompositionWriter;
use App\Domain\Render\ScenePlanException;
use App\Domain\Render\ScenePlanner;
use App\Enums\AnimationFormat;
use App\Enums\AssetType;
use App\Enums\Renderer;
use App\Models\Animation;
use App\Models\Asset;
use App\Models\Channel;
use App\Models\Video;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AnimationFakes;
use Tests\Support\RenderFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    RenderFakes::configure();
    RenderFakes::fakeService();
    Cache::forget(RendererHealthCheck::CACHE_KEY);
});

afterEach(function (): void {
    if (isset($this->templates)) {
        RenderFakes::removeTemplates($this->templates);
    }
});

/**
 * The fixture templates plus a minimal `lottie` (the real one lives in the renderer image, T22b).
 */
function t22aTemplates(): string
{
    $templates = RenderFakes::templates();
    File::ensureDirectoryExists("{$templates}/lottie/landscape");
    file_put_contents("{$templates}/lottie/landscape/index.html", <<<'HTML'
        <!doctype html>
        <html data-composition-variables='[{"id":"animation","type":"string"},{"id":"animation_frames","type":"number"},{"id":"animation_fps","type":"number"},{"id":"loopable","type":"boolean"},{"id":"layout","type":"string"}]'>
        <body><div data-composition-id="lottie" data-width="1920" data-height="1080" data-duration="1"></div></body>
        </html>
        HTML);

    return $templates;
}

/**
 * A library animation with its file on the faked disk.
 *
 * @param  array<string, mixed>  $attributes
 */
function t22aAnimation(array $attributes = [], ?string $json = null): Animation
{
    $json ??= AnimationFakes::json();
    $dotLottie = ($attributes['format'] ?? null) === AnimationFormat::Lottie;
    $path = sprintf('animations/%s.%s', bin2hex(random_bytes(6)), $dotLottie ? 'lottie' : 'json');
    Storage::disk('local')->put($path, $json);

    return Animation::factory()->create([
        'key' => 'gears',
        'path' => $path,
        'sha256' => hash('sha256', $json),
        'size_bytes' => strlen($json),
        ...$attributes,
    ]);
}

/**
 * A ready video whose scenes `$sceneIndexes` (default only s002) are `lottie` scenes with `$params`.
 *
 * @param  array<string, mixed>  $params
 * @param  list<int>  $sceneIndexes
 * @param  array<string, mixed>  $channel
 * @param  list<int>|null  $durations
 */
function t22aVideo(array $params = ['animation' => 'gears'], array $sceneIndexes = [1], array $channel = [], ?array $durations = null): Video
{
    return RenderFakes::readyVideo($durations, $channel, function (array $payload) use ($params, $sceneIndexes): array {
        foreach ($sceneIndexes as $index) {
            $payload['scenes'][$index]['visual'] = ['type' => 'template', 'template' => 'lottie', 'params' => $params];
        }

        return $payload;
    });
}

function t22aPlanner(): ScenePlanner
{
    return app(ScenePlanner::class);
}

describe('lottie scene plan (decision 107)', function (): void {
    it('plans the animation as media with its frames, frame rate, loop flag and layout', function (): void {
        $this->templates = t22aTemplates();
        $animation = t22aAnimation(['frames' => 90, 'fps' => '24.000', 'loopable' => true]);
        $video = t22aVideo(['animation' => 'gears', 'layout' => 'right']);

        $scene = t22aPlanner()->planScene($video, 's002');

        expect($scene?->template)->toBe('lottie')
            ->and($scene?->variables)->toMatchArray([
                'animation' => 'media/animation.json',
                'animation_frames' => 90,
                'animation_fps' => 24.0,
                'loopable' => true,
                'layout' => 'right',
            ])
            ->and($scene?->media['media/animation.json'])->toBe([
                'disk' => 'local',
                'path' => $animation->path,
                'checksum' => $animation->sha256,
            ])
            ->and($scene?->variables)->toHaveKeys(['duration_s', 'fade_in_ms', 'fade_out_ms', 'fade_color', 'color_primary', 'section'])
            ->and($scene?->engine)->toBe(Renderer::HyperFrames);
    });

    it('sends the frame count as an integer and the frame rate as a number', function (): void {
        $this->templates = t22aTemplates();
        t22aAnimation(['frames' => 60, 'fps' => '29.970']);

        $variables = t22aPlanner()->planScene(t22aVideo(), 's002')?->variables ?? [];

        expect($variables['animation_frames'])->toBeInt()
            ->and($variables['animation_fps'])->toBeFloat()->toBe(29.97)
            ->and(json_encode($variables['animation_fps']))->toBe('29.97');
    });

    it('defaults the layout to full, and ignores an unknown one', function (mixed $layout): void {
        $this->templates = t22aTemplates();
        t22aAnimation();

        $params = ['animation' => 'gears', ...($layout === null ? [] : ['layout' => $layout])];

        expect(t22aPlanner()->planScene(t22aVideo($params), 's002')?->variables['layout'])->toBe('full');
    })->with([
        'absent' => [null],
        'unknown' => ['left'],
        'not text' => [5],
    ]);

    it('copies a dotLottie as media/animation.lottie', function (): void {
        $this->templates = t22aTemplates();
        $animation = t22aAnimation(['format' => AnimationFormat::Lottie], (string) file_get_contents(AnimationFakes::dotLottie()));

        $scene = t22aPlanner()->planScene(t22aVideo(), 's002');

        expect($scene?->variables['animation'])->toBe('media/animation.lottie')
            ->and(array_keys($scene?->media ?? []))->toContain('media/animation.lottie')
            ->and($scene?->media['media/animation.lottie']['checksum'])->toBe($animation->sha256);
    });

    it('writes the animation file into the scene composition', function (): void {
        $this->templates = t22aTemplates();
        $json = AnimationFakes::json(['nm' => 'written']);
        t22aAnimation(json: $json);
        $video = t22aVideo();
        $scene = t22aPlanner()->planScene($video, 's002');

        app(SceneCompositionWriter::class)->write((string) $video->getKey(), $scene, 'scene-test');

        $directory = SceneCompositionWriter::compositionDir((string) $video->getKey(), $scene);
        expect(Storage::disk('local')->get("{$directory}/media/animation.json"))->toBe($json)
            ->and(Storage::disk('local')->get("{$directory}/index.html"))->toContain('data-duration="'.$scene->durationSeconds().'"');
    });

    it('uses the channel animation instead of the global one', function (): void {
        $this->templates = t22aTemplates();
        t22aAnimation(['frames' => 30]);
        $video = t22aVideo();
        $channel = Channel::query()->findOrFail($video->scriptRevision->script->channel_id);
        t22aAnimation(['frames' => 120, 'channel_id' => $channel->getKey()]);

        expect(t22aPlanner()->planScene($video, 's002')?->variables['animation_frames'])->toBe(120);
    });

    it('plans many lottie scenes with a bounded number of animation queries', function (): void {
        $this->templates = t22aTemplates();
        t22aAnimation();
        $video = t22aVideo(sceneIndexes: [1, 2, 3, 4]);

        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, 'from `animations`')) {
                $queries++;
            }
        });

        $plan = t22aPlanner()->plan($video);

        expect(collect($plan)->where('template', 'lottie')->count())->toBe(4)
            ->and($queries)->toBe(1);
    });
});

describe('lottie scene that cannot be planned', function (): void {
    it('says the animation is gone when it was deleted after the import', function (): void {
        $this->templates = t22aTemplates();
        t22aAnimation()->delete();

        expect(fn () => t22aPlanner()->planScene(t22aVideo(), 's002'))
            ->toThrow(ScenePlanException::class, 'A cena s002 usa a animação «gears», que não existe mais na biblioteca');
    });

    it('says the animation is gone when its file is missing from the disk', function (): void {
        $this->templates = t22aTemplates();
        $animation = t22aAnimation();
        Storage::disk('local')->delete($animation->path);

        expect(fn () => t22aPlanner()->planScene(t22aVideo(), 's002'))
            ->toThrow(ScenePlanException::class, 'perdeu o arquivo');
    });

    it('does not use the animation of another channel', function (): void {
        $this->templates = t22aTemplates();
        t22aAnimation(['channel_id' => Channel::factory()->create()->getKey()]);

        expect(fn () => t22aPlanner()->planScene(t22aVideo(), 's002'))->toThrow(ScenePlanException::class, '«gears»');
    });

    it('is blocked in Remotion with a message saying lottie exists only in HyperFrames', function (): void {
        $this->templates = t22aTemplates();
        t22aAnimation();
        $video = t22aVideo();

        try {
            t22aPlanner()->plan($video, null, Renderer::Remotion);
            $this->fail('A lottie scene was planned for Remotion.');
        } catch (ScenePlanException $exception) {
            expect($exception->getMessage())
                ->toContain('Template sem implementação no Remotion: lottie')
                ->toContain('existe só no HyperFrames')
                ->and($exception->retryable)->toBeFalse();
        }
    });

    it('still plans a Remotion video without lottie scenes', function (): void {
        $this->templates = t22aTemplates();

        expect(t22aPlanner()->plan(RenderFakes::readyVideo(), null, Renderer::Remotion))->toHaveCount(6);
    });

    it('needs the HyperFrames lottie template folder', function (): void {
        $this->templates = RenderFakes::templates();
        t22aAnimation();

        expect(fn () => t22aPlanner()->planScene(t22aVideo(), 's002'))
            ->toThrow(ScenePlanException::class, 'Template sem implementação no HyperFrames: lottie');
    });
});

describe('lottie scene input hash', function (): void {
    it('changes with the animation file and nothing else in the video', function (): void {
        $this->templates = t22aTemplates();
        $animation = t22aAnimation();
        $video = t22aVideo();
        $before = t22aPlanner()->hashes($video);

        $animation->forceFill(['sha256' => hash('sha256', 'another file')])->save();
        $after = t22aPlanner()->hashes($video);

        expect($after['s002'])->not->toBe($before['s002'])
            ->and(array_diff_key($after, ['s002' => 1]))->toBe(array_diff_key($before, ['s002' => 1]));
    });

    it('changes with the dotLottie player version of the renderer and nothing else', function (): void {
        $this->templates = t22aTemplates();
        t22aAnimation();
        $video = t22aVideo();
        $before = t22aPlanner()->hashes($video);

        RenderFakes::fakeService(dotlottie: '0.51.0');
        Cache::forget(RendererHealthCheck::CACHE_KEY);
        $after = t22aPlanner()->hashes($video);

        expect($after['s002'])->not->toBe($before['s002'])
            ->and(array_diff_key($after, ['s002' => 1]))->toBe(array_diff_key($before, ['s002' => 1]));
    });

    it('changes with the loop flag, the frames and the layout, and stays the same otherwise', function (): void {
        $this->templates = t22aTemplates();
        $animation = t22aAnimation();
        $video = t22aVideo();
        $base = t22aPlanner()->planScene($video, 's002')?->inputHash;

        expect(t22aPlanner()->planScene($video, 's002')?->inputHash)->toBe($base);

        $animation->forceFill(['loopable' => true])->save();
        $loopable = t22aPlanner()->planScene($video, 's002')?->inputHash;
        $animation->forceFill(['frames' => 61])->save();
        $longer = t22aPlanner()->planScene($video, 's002')?->inputHash;

        expect($loopable)->not->toBe($base)
            ->and($longer)->not->toBe($loopable);
    });

    it('blocks planning lottie scenes, and only them, without the player version (retryable)', function (): void {
        $this->templates = t22aTemplates();
        t22aAnimation();
        $video = t22aVideo();
        RenderFakes::fakeService(dotlottie: null);
        Cache::forget(RendererHealthCheck::CACHE_KEY);

        try {
            t22aPlanner()->plan($video);
            $this->fail('A lottie scene was planned without the dotLottie version.');
        } catch (ScenePlanException $exception) {
            expect($exception->getMessage())->toContain('dotlottie')->toContain('s002')
                ->and($exception->retryable)->toBeTrue();
        }

        expect(t22aPlanner()->planScene($video, 's001')?->template)->toBe('narrator_card')
            ->and(t22aPlanner()->planScene($video, 's003')?->template)->toBe('labeled_diagram')
            ->and(t22aPlanner()->planScene(RenderFakes::readyVideo(), 's002')?->template)->toBe('timeline');
    });

    it('is read from /health and kept out of ok', function (): void {
        expect(RendererHealth::fromApi(['ok' => true, 'dotlottie' => '0.50.0'])->dotlottie)->toBe('0.50.0')
            ->and(RendererHealth::fromApi(['ok' => true, 'dotlottie' => ''])->dotlottie)->toBeNull()
            ->and(RendererHealth::fromApi(['ok' => true, 'dotlottie' => 5])->dotlottie)->toBeNull()
            ->and(RendererHealth::fromApi(['ok' => true])->dotlottie)->toBeNull();

        RenderFakes::fakeService(dotlottie: null);
        Cache::forget(RendererHealthCheck::CACHE_KEY);
        $check = app(RendererHealthCheck::class);

        expect($check->current()['ok'])->toBeTrue()
            ->and($check->current()['problem'])->toBeNull()
            ->and($check->dotlottie())->toBeNull()
            ->and($check->engineProblem(Renderer::HyperFrames))->toBeNull();

        RenderFakes::fakeService(dotlottie: '0.50.0');
        Cache::forget(RendererHealthCheck::CACHE_KEY);

        expect($check->dotlottie())->toBe('0.50.0');
    });

    it('leaves the hash of every other scene as it was (golden values of RenderComparisonFixesTest)', function (): void {
        $this->templates = t22aTemplates();
        t22aAnimation();
        $video = t22aVideo(
            channel: ['id' => '019af3c2-7b1c-7d2e-8f3a-00000000c0de', 'name' => 'Golden Channel', 'style' => []],
            durations: [1_200, 1_500, 900, 1_100, 2_000, 700],
        );
        foreach (Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Visual)->get() as $image) {
            $image->forceFill(['checksum' => hash('sha256', 'golden-'.$image->scene_key)])->save();
        }

        $hashes = t22aPlanner()->hashes($video, '0.10.15', Renderer::HyperFrames);

        // The values of the golden test of T16c: computed on `main` before the lottie template existed.
        expect($hashes)->toHaveKey('s002')
            ->and($hashes['s002'])->not->toBe('eb873b77bdd5b32e4d8a396893ac1248746bc79ac052bcf565d0c11b35f5658c')
            ->and(array_diff_key($hashes, ['s002' => 1]))->toBe([
                's001' => '6ce0b6bf2dd60d01d8eb668c23f017e5159ade77f7ca12fca913c40fe150d938',
                's003' => '3d12bd00c6da2024ad061c06046ed790a9524bb8dc4a0c1d5bb1252238415f16',
                's004' => '7360a3645c3b345bfb31fab9e0ccd838793677d255c4a170ef005d2135eca39c',
                's005' => '73c8068c254b48b74ed8cabba2bd66d1073d96dd9af6c3f2d76712ee24cca0ad',
                's006' => 'ed8c4f4fc91c171b99b10c3e1ed5c72267f6ac06882f5d0d8120cea9c9d4bf79',
            ]);
    });
});
