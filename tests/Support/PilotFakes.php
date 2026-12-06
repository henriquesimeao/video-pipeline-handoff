<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Animations\Pilot\GeneratedPage;
use App\Enums\AssetType;
use App\Models\ProviderPrice;
use App\Models\Video;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use WeakReference;

/**
 * Fixtures for the animation pilot tests (T23a): a produced video with audio and alignment files, the Anthropic prices,
 * a templates folder with the renderer's `generated_animation/landscape/guard.js`, and a fake render service for
 * `/lint`, `/snapshots` and `/renders`. Never calls a real service.
 */
final class PilotFakes
{
    /** Milliseconds per character of the fake narration audio. */
    public const int MS_PER_CHAR = 20;

    public const string GUARD = '/* guard */ window.__guard = true;';

    /** @var WeakReference<object>|null */
    private static ?WeakReference $faked = null;

    /** @var (Closure(Request): mixed)|null */
    private static ?Closure $lint = null;

    /** @var (Closure(Request): mixed)|null */
    private static ?Closure $snapshots = null;

    private static ?string $templates = null;

    private static ?string $output = null;

    /**
     * Renderer config, a temporary templates folder (with guard.js), a temporary output folder, faked sleeps.
     */
    public static function setUp(): void
    {
        RenderFakes::configure();
        self::$templates = RenderFakes::templates();
        File::ensureDirectoryExists(self::$templates.'/generated_animation/landscape');
        File::put(self::$templates.'/generated_animation/landscape/guard.js', self::GUARD);
        File::put(self::$templates.'/generated_animation/landscape/README.md', '# not copied');

        self::$output = sys_get_temp_dir().'/t23a-output-'.bin2hex(random_bytes(6));
        config()->set('pipeline.animation.output_path', self::$output);
        config()->set('services.anthropic.key', AnthropicFakes::KEY);

        Sleep::fake();
    }

    public static function tearDown(): void
    {
        if (self::$templates !== null) {
            RenderFakes::removeTemplates(self::$templates);
        }

        if (self::$output !== null && str_starts_with(self::$output, sys_get_temp_dir().'/t23a-output-')) {
            File::deleteDirectory(self::$output);
        }

        self::$templates = null;
        self::$output = null;
    }

    public static function templatesPath(): string
    {
        return (string) self::$templates;
    }

    public static function outputPath(): string
    {
        return (string) self::$output;
    }

    /**
     * The Anthropic prices of the reference table (US$ 4 / 20 per 1M tokens).
     */
    public static function prices(): void
    {
        foreach ([['claude-opus-5-5-input', '4.000000'], ['claude-opus-5-5-output', '20.000000']] as [$sku, $price]) {
            ProviderPrice::factory()->create([
                'provider' => 'anthropic',
                'sku' => $sku,
                'unit_type' => '1M tokens',
                'unit_price_usd' => $price,
                'valid_from' => '2026-01-01',
            ]);
        }
    }

    /**
     * A produced video of the example (audio, captions, images done), every scene with an alignment file whose
     * characters last {@see MS_PER_CHAR} ms, and audio of the same length.
     *
     * @param  (Closure(array<string, mixed>): array<string, mixed>)|null  $payload
     * @param  list<string>|null  $withoutAlignment  scenes left without alignment file
     */
    public static function video(?Closure $payload = null, ?array $withoutAlignment = null): Video
    {
        $revision = AudioFakes::revision(payload: $payload);
        $scenes = array_values($revision->payload['scenes']);
        $durations = array_map(static fn (array $scene): int => mb_strlen($scene['narration']) * self::MS_PER_CHAR, $scenes);
        $video = RenderFakes::readyVideoOf($revision, $durations);

        foreach ($scenes as $scene) {
            if (in_array($scene['scene_id'], $withoutAlignment ?? [], true)) {
                continue;
            }

            $file = AlignmentFixtures::file($scene['scene_id'], $scene['narration'], $scene['section'] ?? '', msPerChar: self::MS_PER_CHAR);
            RenderFakes::asset($video, null, AssetType::Alignment, $scene['scene_id'], "audio/{$scene['scene_id']}-{$video->getKey()}.alignment.json", AlignmentFixtures::json($file), ['has_alignment' => true]);
        }

        return $video;
    }

    /**
     * A payload changer that turns scene `$sceneId` into a `generated_animation` scene.
     *
     * @param  array<string, mixed>  $params
     * @return Closure(array<string, mixed>): array<string, mixed>
     */
    public static function generatedScene(string $sceneId = 's003', array $params = ['brief' => 'A safety brake whose spring-loaded teeth bite into the guide rail.']): Closure
    {
        return static function (array $payload) use ($sceneId, $params): array {
            foreach ($payload['scenes'] as $index => $scene) {
                if ($scene['scene_id'] === $sceneId) {
                    $payload['scenes'][$index]['visual'] = ['type' => 'template', 'template' => GeneratedPage::TEMPLATE_KEY, 'params' => $params];
                }
            }

            return $payload;
        };
    }

    /**
     * Fakes the render service. Defaults: `/lint` ok; `/snapshots` writes one PNG per time; `/renders` writes the MP4
     * and answers done on the first poll.
     *
     * @param  (Closure(Request): mixed)|null  $lint
     * @param  (Closure(Request): mixed)|null  $snapshots
     * @param  (Closure(Request): mixed)|null  $renders
     */
    public static function fakeRenderer(?Closure $lint = null, ?Closure $snapshots = null, ?Closure $renders = null): void
    {
        self::$lint = $lint ?? static fn (): mixed => Http::response(['ok' => true, 'errors' => [], 'warnings' => []]);
        self::$snapshots = $snapshots ?? static function (Request $request): mixed {
            $paths = [];
            foreach ($request['at'] as $at) {
                $path = $request['output_dir'].'/at-'.$at.'s.png';
                Storage::disk('local')->put($path, VisualFakes::png(32, 18));
                $paths[] = $path;
            }

            return Http::response(['paths' => $paths]);
        };

        RenderFakes::fakeService(renders: $renders ?? self::rendersDone());

        $factory = Http::getFacadeRoot();
        if (self::$faked?->get() === $factory) {
            return;
        }

        self::$faked = WeakReference::create($factory);

        Http::fake([
            RenderFakes::URL.'/lint' => static fn (Request $request): mixed => (self::$lint)($request),
            RenderFakes::URL.'/snapshots' => static fn (Request $request): mixed => (self::$snapshots)($request),
        ]);
    }

    /**
     * `/renders` that writes the output on submit and is done on the first poll.
     *
     * @return Closure(Request): mixed
     */
    public static function rendersDone(): Closure
    {
        return static function (Request $request): mixed {
            if ($request->method() === 'POST') {
                Storage::disk('local')->put((string) $request['output'], 'MP4-'.$request['id']);
                self::$outputs[(string) $request['id']] = (string) $request['output'];

                return Http::response(RenderFakes::status((string) $request['id'], 'running'), 202);
            }

            $id = basename($request->url());

            return Http::response(RenderFakes::status($id, 'done', ['output' => self::$outputs[$id] ?? null, 'duration_ms' => 2_000, 'size_bytes' => 1_234]));
        };
    }

    /**
     * `/renders` whose job fails with the page's message.
     *
     * @return Closure(Request): mixed
     */
    public static function rendersFailing(string $error, array $tail = []): Closure
    {
        return static fn (Request $request): mixed => $request->method() === 'POST'
            ? Http::response(RenderFakes::status((string) $request['id'], 'queued'), 202)
            : Http::response(RenderFakes::status(basename($request->url()), 'failed', ['error' => $error, 'log_tail' => $tail]));
    }

    /** @var array<string, string> render id → output path */
    private static array $outputs = [];

    /**
     * Decoded bodies of the requests to a renderer path (`/lint`, `/snapshots`, `/renders`).
     *
     * @return list<array<string, mixed>>
     */
    public static function bodies(string $path, string $method = 'POST'): array
    {
        return array_values(array_map(
            static fn (Request $request): array => is_array($decoded = json_decode($request->body(), true)) ? $decoded : [],
            array_filter(RenderFakes::requests($path), static fn (Request $request): bool => $request->method() === $method),
        ));
    }
}
