<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\VideoStatus;
use App\Models\Channel;
use App\Models\Video;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use ZipArchive;

/**
 * Lottie and dotLottie files for the animation library tests (decision 107): hand-made minimal animations written
 * to temporary files, never a third-party asset.
 */
final class AnimationFakes
{
    /**
     * A minimal valid Lottie animation (60 frames at 30 fps, 512×512, no layers), with `$overrides` merged in.
     *
     * @param  array<string, mixed>  $overrides  a `null` value removes the key
     * @return array<string, mixed>
     */
    public static function animation(array $overrides = []): array
    {
        $animation = [
            'v' => '5.7.0',
            'fr' => 30,
            'ip' => 0,
            'op' => 60,
            'w' => 512,
            'h' => 512,
            'nm' => 'Gear',
            'layers' => [],
            'assets' => [],
        ];

        foreach ($overrides as $key => $value) {
            if ($value === null) {
                unset($animation[$key]);
            } else {
                $animation[$key] = $value;
            }
        }

        return $animation;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function json(array $overrides = []): string
    {
        return json_encode(self::animation($overrides), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Writes `$contents` to a new temporary file and returns its path (removed when the test process ends).
     */
    public static function file(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 't22a-');
        if ($path === false || file_put_contents($path, $contents) === false) {
            throw new RuntimeException('Cannot write a temporary file.');
        }

        register_shutdown_function(static function () use ($path): void {
            if (is_file($path)) {
                unlink($path);
            }
        });

        return $path;
    }

    /**
     * A dotLottie file (zip) and its path: `manifest.json` plus `animations/<id>.json`, with any `$entries`
     * (name → bytes) added as they are.
     *
     * @param  array<string, mixed>  $animation  overrides of {@see animation()}
     * @param  array<string, mixed>|null  $manifest  null = the default manifest naming the animation `gear`; `[]` omits it
     * @param  array<string, string>  $entries
     */
    public static function dotLottie(array $animation = [], ?array $manifest = null, array $entries = [], string $animationName = 'animations/gear.json'): string
    {
        $path = self::file('');
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create the zip.');
        }

        if ($manifest !== []) {
            $zip->addFromString('manifest.json', json_encode($manifest ?? ['version' => '1', 'generator' => 'tests', 'animations' => [['id' => 'gear']]], JSON_THROW_ON_ERROR));
        }

        if ($animationName !== '') {
            $zip->addFromString($animationName, self::json($animation));
        }

        foreach ($entries as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }

        $zip->close();

        return $path;
    }

    public static function upload(string $name, string $contents): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $contents);
    }

    /**
     * A video in `$status` whose script revision (the contract example) has scene s002 turned into a `lottie` scene
     * that uses the animation `$key`, on a new channel; the script is titled `$title`.
     */
    public static function video(string $key, VideoStatus $status = VideoStatus::Review, string $title = 'Why elevators almost never fall'): Video
    {
        $revision = AudioFakes::revision(payload: function (array $payload) use ($key): array {
            $payload['scenes'][1]['visual'] = ['type' => 'template', 'template' => 'lottie', 'params' => ['animation' => $key]];

            return $payload;
        });
        $revision->script->update(['title' => $title]);

        return Video::factory()->create(['script_revision_id' => $revision->getKey(), 'status' => $status]);
    }

    /**
     * The channel the script of a video belongs to.
     */
    public static function channelOf(Video $video): Channel
    {
        return Channel::query()->findOrFail($video->scriptRevision->script->channel_id);
    }
}
