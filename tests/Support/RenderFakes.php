<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Render\RendererHealthCheck;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoStatus;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\ScriptRevision;
use App\Models\Video;
use Closure;
use FilesystemIterator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use WeakReference;

/**
 * Fixtures and a fake render service for the render tests (T14c). Never calls the real service.
 *
 * The example revision (AudioFakes) has: s001 `character`, s002 `timeline`, s003 and s004 `labeled_diagram`, s005
 * `stock`, s006 `character`; pauses before each scene 0/700/300/700/300/700 ms.
 */
final class RenderFakes
{
    public const string URL = 'renderer:8080';

    public const string TOKEN = 'renderer-test-token-t14c';

    /** Scenes with an image (diagram illustrations and the stock photo). */
    public const array IMAGE_SCENES = ['s003', 's004', 's005'];

    /** @var WeakReference<object>|null the HTTP factory the stubs were registered on */
    private static ?WeakReference $faked = null;

    /** @var (Closure(Request): mixed)|null */
    private static ?Closure $renders = null;

    /** @var (Closure(Request): mixed)|null */
    private static ?Closure $assemblies = null;

    private static bool $healthy = true;

    private static ?string $hyperframes = self::HYPERFRAMES;

    private static ?string $remotion = self::REMOTION;

    private static ?string $remotionBundle = self::REMOTION_BUNDLE;

    private static ?string $clipFit = self::CLIP_FIT;

    private static ?string $dotlottie = self::DOTLOTTIE;

    private static ?string $three = self::THREE;

    public const string HYPERFRAMES = '0.10.15';

    /** Version of three.js answered by `/health` (`three`, decision 110). */
    public const string THREE = '0.187.0';

    /** Version of the dotLottie player answered by `/health` (`dotlottie`, decision 107). */
    public const string DOTLOTTIE = '0.50.0';

    public const string REMOTION = '4.0.400';

    /** sha256 of the fake Remotion bundle answered by `/health` (`remotion_bundle`). */
    public const string REMOTION_BUNDLE = 'b1d2c3e4f5a60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    /** sha256 answered by `/health` as `clip_fit` (how the service fits a character clip, T18g). */
    public const string CLIP_FIT = 'c1f2a3b4d5e60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f01';

    /** The Remotion version as it enters the scene hash ({@see RendererHealthCheck::engineVersion()}). */
    public const string REMOTION_BUILD = self::REMOTION.'+'.self::REMOTION_BUNDLE;

    /** The Remotion version as stored in a final's `engine_version` and shown on the page. */
    public const string REMOTION_LABEL = self::REMOTION.'+b1d2c3e4f5a6';

    /**
     * Copies the fixture templates into a temporary folder and points `services.renderer.templates_path` to it, so a
     * test may change them.
     */
    public static function templates(): string
    {
        $target = sys_get_temp_dir().'/t14c-templates-'.bin2hex(random_bytes(6));
        File::copyDirectory(base_path('tests/Fixtures/hyperframes'), $target);
        config()->set('services.renderer.templates_path', $target);

        return $target;
    }

    public static function removeTemplates(string $path): void
    {
        if (str_starts_with($path, sys_get_temp_dir().'/t14c-templates-')) {
            File::deleteDirectory($path);
        }
    }

    public static function configure(): void
    {
        config()->set('services.renderer.url', 'http://'.self::URL);
        config()->set('services.renderer.token', self::TOKEN);
        config()->set('services.renderer.templates_path', base_path('tests/Fixtures/hyperframes'));
    }

    /**
     * A producing video of the example revision whose audio, captions, images and music are done, with their files
     * on the faked `local` disk.
     *
     * @param  list<int>|null  $durations  audio duration of each scene (default 500 ms each)
     * @param  array<string, mixed>  $channel  channel attributes
     * @param  (Closure(array<string, mixed>): array<string, mixed>)|null  $payload
     */
    public static function readyVideo(?array $durations = null, array $channel = [], ?Closure $payload = null, bool $withMusic = true): Video
    {
        $revision = AudioFakes::revision(channel: $channel, payload: function (array $data) use ($payload, $withMusic): array {
            if (! $withMusic) {
                unset($data['music']);
            }

            return $payload === null ? $data : $payload($data);
        });

        return self::readyVideoOf($revision, $durations, $withMusic);
    }

    /**
     * @param  list<int>|null  $durations
     */
    public static function readyVideoOf(ScriptRevision $revision, ?array $durations = null, bool $withMusic = true): Video
    {
        $video = Video::factory()->producing()->create(['script_revision_id' => $revision->getKey()]);
        $payload = $revision->payload;
        $scenes = is_array($payload) ? $payload['scenes'] : [];

        foreach (array_values($scenes) as $index => $scene) {
            $sceneId = $scene['scene_id'];
            $audioStep = self::doneStep($video, PipelineStepName::Audio, $sceneId);
            self::asset($video, $audioStep, AssetType::Audio, $sceneId, "audio/{$sceneId}-{$video->getKey()}.wav", 'RIFF', [
                'duration_ms' => $durations[$index] ?? AudioFakes::SCENE_MS,
                'sample_rate' => 44_100,
            ]);

            $type = $scene['visual']['type'] ?? null;
            if (in_array($type, ['ai_image', 'ai_video', 'stock'], true) || ($scene['visual']['template'] ?? null) === 'labeled_diagram') {
                $visualStep = self::doneStep($video, PipelineStepName::Visual, $sceneId);
                self::asset($video, $visualStep, AssetType::Visual, $sceneId, "images/{$sceneId}-{$video->getKey()}.jpg", VisualFakes::jpeg(32, 18), [
                    'source_type' => $type,
                ]);
            }
        }

        self::doneStep($video, PipelineStepName::Captions, null);
        self::asset($video, null, AssetType::Audio, null, "videos/{$video->getKey()}/narration.wav", 'RIFF-narration', ['duration_ms' => 1]);

        if ($withMusic) {
            $musicStep = self::doneStep($video, PipelineStepName::Music, null);
            self::asset($video, $musicStep, AssetType::Music, null, "music/{$video->getKey()}.mp3", 'ID3-music', ['length_ms' => 150_000]);
        }

        return $video;
    }

    public static function doneStep(Video $video, PipelineStepName $name, ?string $sceneKey): PipelineStep
    {
        return PipelineStep::query()->create([
            'video_id' => $video->getKey(),
            'step' => $name,
            'scene_key' => $sceneKey,
            'status' => PipelineStepStatus::Done,
            'attempts' => 1,
            'finished_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function asset(Video $video, ?PipelineStep $step, AssetType $type, ?string $sceneKey, string $path, string $bytes, array $meta = []): Asset
    {
        Storage::disk('local')->put($path, $bytes);

        return Asset::query()->create([
            'video_id' => $video->getKey(),
            'pipeline_step_id' => $step?->getKey(),
            'type' => $type,
            'scene_key' => $sceneKey,
            'disk' => 'local',
            'path' => $path,
            'meta' => ['reused_from_asset_id' => null, ...$meta],
            'checksum' => hash('sha256', $bytes),
            'input_hash' => hash('sha256', $path),
        ]);
    }

    /**
     * Status answer of a render or assembly.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function status(string $id, string $status, array $extra = []): array
    {
        return ['id' => $id, 'status' => $status, 'progress' => $status === 'done' ? 1 : 0.4, 'log_tail' => [], ...$extra];
    }

    /**
     * Fakes the render service. Defaults: `/health` ok; `POST /renders` and `POST /assemblies` → 202 `queued`;
     * `GET` → `running`. The handlers receive the request.
     *
     * Can be called again in the same test to change the answers: `Http::fake()` keeps the first matching stub, so
     * the stubs are registered once per HTTP factory and delegate to the handlers of the latest call.
     *
     * @param  (Closure(Request): mixed)|null  $renders
     * @param  (Closure(Request): mixed)|null  $assemblies
     * @param  string|null  $hyperframes  version answered by `/health` (null: none)
     * @param  string|null  $remotion  Remotion version answered by `/health` (null: an image without it)
     * @param  string|null  $remotionBundle  `remotion_bundle` answered by `/health` (null: the bundle is missing)
     * @param  string|null  $clipFit  `clip_fit` answered by `/health` (null: an image without it; not part of `ok`)
     * @param  string|null  $dotlottie  `dotlottie` answered by `/health` (null: an image without the player; not part of `ok`)
     * @param  string|null  $three  `three` answered by `/health` (null: an image without three.js nor `/lint`; not part of `ok`)
     */
    public static function fakeService(
        ?Closure $renders = null,
        ?Closure $assemblies = null,
        bool $healthy = true,
        ?string $hyperframes = self::HYPERFRAMES,
        ?string $remotion = self::REMOTION,
        ?string $remotionBundle = self::REMOTION_BUNDLE,
        ?string $clipFit = self::CLIP_FIT,
        ?string $dotlottie = self::DOTLOTTIE,
        ?string $three = self::THREE,
    ): void {
        self::$renders = $renders ?? static fn (Request $request): mixed => $request->method() === 'POST'
            ? Http::response(self::status((string) $request['id'], 'queued'), 202)
            : Http::response(self::status(basename($request->url()), 'running'));
        self::$assemblies = $assemblies ?? static fn (Request $request): mixed => $request->method() === 'POST'
            ? Http::response(self::status((string) $request['id'], 'queued'), 202)
            : Http::response(self::status(basename($request->url()), 'running'));
        self::$healthy = $healthy;
        self::$hyperframes = $hyperframes;
        self::$remotion = $remotion;
        self::$remotionBundle = $remotionBundle;
        self::$clipFit = $clipFit;
        self::$dotlottie = $dotlottie;
        self::$three = $three;

        $factory = Http::getFacadeRoot();
        if (self::$faked?->get() === $factory) {
            return;
        }

        self::$faked = WeakReference::create($factory);

        Http::fake([
            self::URL.'/health' => static function (): mixed {
                // As the service (T16a): `ok` only when every tool and the Remotion bundle are there, 503 otherwise.
                $ok = self::$healthy && self::$hyperframes !== null && self::$remotion !== null && self::$remotionBundle !== null;

                return Http::response([
                    'ok' => $ok,
                    'hyperframes' => self::$hyperframes,
                    'ffmpeg' => self::$healthy ? '8.0.1' : null,
                    'chromium' => '140',
                    'remotion' => self::$remotion,
                    'remotion_bundle' => self::$remotionBundle,
                    'clip_fit' => self::$clipFit,
                    'dotlottie' => self::$dotlottie,
                    'three' => self::$three,
                ], $ok ? 200 : 503);
            },
            self::URL.'/renders*' => static fn (Request $request): mixed => (self::$renders)($request),
            self::URL.'/assemblies*' => static fn (Request $request): mixed => (self::$assemblies)($request),
        ]);
    }

    /**
     * Requests to the render service so far (optionally only those whose path starts with `$path`).
     *
     * @return list<Request>
     */
    public static function requests(string $path = ''): array
    {
        return array_values(array_map(
            static fn (array $pair): Request => $pair[0],
            array_filter(
                Http::recorded()->all(),
                static fn (array $pair): bool => str_contains($pair[0]->url(), self::URL.$path),
            ),
        ));
    }

    /**
     * Relative paths of every file under a folder of the faked `local` disk.
     *
     * @return list<string>
     */
    public static function filesUnder(string $directory): array
    {
        $root = Storage::disk('local')->path($directory);
        if (! is_dir($root)) {
            return [];
        }

        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = substr((string) $file, strlen($root) + 1);
        }
        sort($files);

        return $files;
    }

    public static function videoStatus(Video $video): VideoStatus
    {
        return $video->refresh()->status;
    }
}
