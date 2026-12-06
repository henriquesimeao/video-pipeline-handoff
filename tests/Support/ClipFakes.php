<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\AssetType;
use App\Models\Asset;
use App\Models\Character;
use App\Models\CharacterClip;
use App\Models\ScriptRevision;
use App\Models\Video;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use WeakReference;

/**
 * Fixtures of the character scenes and the clip bank (T18a, decision 104): a fake `POST /probe` of the render service,
 * bank clips with a file on the faked `local` disk, and the example revision on a channel with a ready `reference`
 * character, whose character scenes s001 (pose `e1`, emotion `G1`) and s006 (pose `E2`) carry codes. Never calls a
 * real service.
 */
final class ClipFakes
{
    public const string PROBE_URL = RenderFakes::URL.'/probe';

    /** @var WeakReference<object>|null the HTTP factory the stub was registered on */
    private static ?WeakReference $faked = null;

    /** @var (Closure(Request, int): mixed)|null */
    private static ?Closure $respond = null;

    private static int $count = 0;

    /**
     * Fakes `POST /probe`: an 8 s, 1280×720, 24 fps H.264 clip by default. `$respond` receives the request (its
     * `path`) and its 1-based number. Can be called again in the same test to change the answer (`Http::fake()` keeps
     * the first matching stub, so the stub is registered once per HTTP factory and delegates to the latest handler).
     *
     * @param  (Closure(Request, int): mixed)|null  $respond
     */
    public static function fakeProbe(?Closure $respond = null): void
    {
        RenderFakes::configure();
        self::$count = 0;
        self::$respond = $respond ?? static fn (): mixed => Http::response(self::probe());

        $factory = Http::getFacadeRoot();
        if (self::$faked?->get() === $factory) {
            return;
        }

        self::$faked = WeakReference::create($factory);

        Http::fake([
            self::PROBE_URL => static function (Request $request): mixed {
                self::$count++;

                return (self::$respond)($request, self::$count);
            },
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function probe(int $durationMs = 8_000, int $frames = 192, float $fps = 24.0, int $width = 1280, int $height = 720): array
    {
        return [
            'duration_ms' => $durationMs,
            'frames' => $frames,
            'fps' => $fps,
            'width' => $width,
            'height' => $height,
            'codec' => 'h264',
            'pix_fmt' => 'yuv420p',
            'has_audio' => false,
        ];
    }

    /**
     * `/probe` requests sent so far.
     *
     * @return list<Request>
     */
    public static function probeRequests(): array
    {
        return array_values(array_map(
            static fn (array $pair): Request => $pair[0],
            array_filter(Http::recorded()->all(), static fn (array $pair): bool => str_contains($pair[0]->url(), self::PROBE_URL)),
        ));
    }

    /**
     * A bank clip with its file on the faked `local` disk.
     *
     * @param  list<string>  $codes
     */
    public static function clip(Character $character, array $codes = [], int $durationMs = 8_000, bool $reusable = true, ?string $label = null): CharacterClip
    {
        $clip = CharacterClip::factory()->duration($durationMs)->codes($codes)->create([
            'character_id' => $character->getKey(),
            'reusable' => $reusable,
            'label' => $label,
        ]);
        $bytes = 'mp4-'.$clip->getKey();
        Storage::disk('local')->put($clip->path, $bytes);
        $clip->forceFill(['sha256' => hash('sha256', $bytes)])->save();

        return $clip;
    }

    /**
     * A temporary folder with the given files (name → bytes); returns its absolute path.
     *
     * @param  array<string, string>  $files
     */
    public static function folder(array $files): string
    {
        $directory = sys_get_temp_dir().'/t18a-clips-'.Str::lower((string) Str::ulid());
        File::ensureDirectoryExists($directory);

        foreach ($files as $name => $bytes) {
            file_put_contents("{$directory}/{$name}", $bytes);
        }

        return $directory;
    }

    public static function removeFolders(): void
    {
        foreach (glob(sys_get_temp_dir().'/t18a-clips-*', GLOB_ONLYDIR) ?: [] as $directory) {
            File::deleteDirectory($directory);
        }
    }

    /**
     * The contract example on a new channel of `$character`, with codes on the character scenes s001 (`e1`, `G1`)
     * and s006 (`E2` and the non-code emotion `happy`).
     *
     * @param  array<string, mixed>  $channel
     * @param  (Closure(array<string, mixed>): array<string, mixed>)|null  $payload  further changes
     */
    public static function revision(?Character $character, array $channel = [], ?Closure $payload = null): ScriptRevision
    {
        return AudioFakes::revision(
            channel: ['character_id' => $character?->getKey(), ...$channel],
            payload: static function (array $data) use ($payload): array {
                foreach ($data['scenes'] as $index => $scene) {
                    $data['scenes'][$index]['character'] = match ($scene['scene_id']) {
                        's001' => ['pose' => 'e1', 'emotion' => 'G1'],
                        's006' => ['pose' => 'E2', 'emotion' => 'happy'],
                        default => $scene['character'] ?? ['visible' => false],
                    };
                }

                return $payload === null ? $data : $payload($data);
            },
        );
    }

    /**
     * The audio assets of every scene of the video (durations in ms, default 500 each), as the audio step leaves them.
     *
     * @param  list<int>  $durations
     */
    public static function audio(Video $video, array $durations = []): void
    {
        $payload = $video->scriptRevision?->payload;

        foreach (array_values(is_array($payload) ? $payload['scenes'] : []) as $index => $scene) {
            RenderFakes::asset($video, null, AssetType::Audio, $scene['scene_id'], "audio/{$scene['scene_id']}-{$video->getKey()}.wav", 'RIFF', [
                'duration_ms' => $durations[$index] ?? AudioFakes::SCENE_MS,
                'sample_rate' => 44_100,
            ]);
        }
    }

    /**
     * The video's current `visual` asset of a scene.
     */
    public static function visualOf(Video $video, string $sceneId): ?Asset
    {
        return Asset::query()
            ->where('video_id', $video->getKey())
            ->where('type', AssetType::Visual)
            ->where('scene_key', $sceneId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }
}
