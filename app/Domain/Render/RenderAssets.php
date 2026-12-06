<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Enums\AssetType;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * The `render` assets of a video (decision 92), on disk `local`:
 *
 * - one per scene (`scene_key` = scene id, `input_hash` = {@see PlannedScene::$inputHash}): the intermediate MP4
 *   `renders/<video_id>/scenes/<scene_id>/<input_hash>/scene.mp4`. Meta: `kind` `scene`, `input_hash`, `frames`,
 *   `fps`, `duration_ms`, `size_bytes`, `template`, `render_id`, `reused_from_asset_id` (nullable). A scene with the
 *   same input hash in another video of the channel reuses the file (the hash has the channel id);
 * - the final video (`scene_key` null): `renders/<video_id>/final/<ulid>.mp4`. Meta: `kind` `final`, `duration_ms`,
 *   `size_bytes`, `frames`, `loudness` (`integrated`, `true_peak`, `lra`), `normalization_type`, `warnings`, `video`
 *   (codec, profile, size, fps, GOP), `render_id`.
 *
 * Rows are replaced when a scene or the final video is rendered again; a file is deleted only when no asset row
 * references it any more (scene files are shared by reuse). Render steps have no cost: no ledger rows.
 */
final class RenderAssets
{
    public const string DISK = 'local';

    public const string KIND_SCENE = 'scene';

    public const string KIND_FINAL = 'final';

    /** Newest assets with the same hash checked for a file on disk before giving up on reuse. */
    private const int MAX_REUSE_CANDIDATES = 20;

    public static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /**
     * A scene render with that input hash whose file is on disk (the newest).
     */
    public function findReusable(string $inputHash, string $sceneKey): ?Asset
    {
        return Asset::query()
            ->where('type', AssetType::Render)
            ->where('scene_key', $sceneKey)
            ->where('input_hash', $inputHash)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_REUSE_CANDIDATES)
            ->get()
            ->first(fn (Asset $asset): bool => self::kind($asset) === self::KIND_SCENE && self::fileExists($asset));
    }

    /**
     * The video's current render of a scene (newest row).
     */
    public function scene(Video $video, string $sceneKey): ?Asset
    {
        return Asset::query()
            ->where('video_id', $video->getKey())
            ->where('type', AssetType::Render)
            ->where('scene_key', $sceneKey)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The video's final render (newest row), if any.
     */
    public function final(Video $video): ?Asset
    {
        return Asset::query()
            ->where('video_id', $video->getKey())
            ->where('type', AssetType::Render)
            ->whereNull('scene_key')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Creates the video's render asset of a scene and deletes its previous render rows of that scene. Call inside a
     * transaction; pass the result to {@see deleteUnreferencedFiles()} after it commits.
     *
     * @param  array<string, mixed>  $meta
     * @return list<array{disk: string, path: string}> files of the removed rows
     */
    public function attachScene(Video $video, PipelineStep $step, string $sceneKey, string $inputHash, string $path, string $checksum, array $meta): array
    {
        $created = Asset::query()->create([
            'video_id' => $video->getKey(),
            'pipeline_step_id' => $step->getKey(),
            'type' => AssetType::Render,
            'scene_key' => $sceneKey,
            'disk' => self::DISK,
            'path' => $path,
            'meta' => ['kind' => self::KIND_SCENE, 'input_hash' => $inputHash, 'reused_from_asset_id' => null, ...$meta],
            'checksum' => $checksum,
            'input_hash' => $inputHash,
        ]);

        return $this->removeOthers($video, $sceneKey, $created);
    }

    /**
     * A reused scene render for `$video`: a row pointing to `$source`'s file.
     *
     * @return list<array{disk: string, path: string}>
     */
    public function attachReused(Video $video, PipelineStep $step, Asset $source): array
    {
        $meta = self::meta($source);
        $reusedFrom = $meta['reused_from_asset_id'] ?? null;
        $meta['reused_from_asset_id'] = is_string($reusedFrom) && $reusedFrom !== '' ? $reusedFrom : (string) $source->getKey();

        $created = Asset::query()->create([
            'video_id' => $video->getKey(),
            'pipeline_step_id' => $step->getKey(),
            'type' => AssetType::Render,
            'scene_key' => $source->scene_key,
            'disk' => $source->disk,
            'path' => $source->path,
            'meta' => $meta,
            'checksum' => $source->checksum,
            'input_hash' => $source->input_hash,
        ]);

        return $this->removeOthers($video, (string) $source->scene_key, $created);
    }

    /**
     * Creates the video's final render asset and deletes its previous final rows. Call inside a transaction; pass
     * the result to {@see deleteUnreferencedFiles()} after it commits (old final files are kept until then).
     *
     * @param  array<string, mixed>  $meta
     * @return list<array{disk: string, path: string}>
     */
    public function attachFinal(Video $video, PipelineStep $step, string $path, string $checksum, array $meta): array
    {
        $created = Asset::query()->create([
            'video_id' => $video->getKey(),
            'pipeline_step_id' => $step->getKey(),
            'type' => AssetType::Render,
            'scene_key' => null,
            'disk' => self::DISK,
            'path' => $path,
            'meta' => ['kind' => self::KIND_FINAL, ...$meta],
            'checksum' => $checksum,
            'input_hash' => null,
        ]);

        $old = Asset::query()
            ->where('video_id', $video->getKey())
            ->where('type', AssetType::Render)
            ->whereNull('scene_key')
            ->whereKeyNot($created->getKey())
            ->get();

        $removed = $old->map(fn (Asset $asset): array => ['disk' => $asset->disk, 'path' => $asset->path])->values()->all();
        $old->each(fn (Asset $asset): ?bool => $asset->delete());

        return $removed;
    }

    /**
     * Deletes the files no asset row references any more. For a scene render, its composition folder goes too.
     *
     * @param  list<array{disk: string, path: string}>  $files
     */
    public function deleteUnreferencedFiles(array $files): void
    {
        foreach ($files as $file) {
            if (Asset::query()->where('disk', $file['disk'])->where('path', $file['path'])->exists()) {
                continue;
            }

            $disk = Storage::disk($file['disk']);
            $disk->delete($file['path']);

            if (basename($file['path']) === 'scene.mp4' && str_starts_with($file['path'], 'renders/')) {
                $disk->deleteDirectory(dirname($file['path']).'/composition');
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function meta(Asset $asset): array
    {
        $meta = $asset->getAttribute('meta');

        /** @var array<string, mixed> */
        return is_array($meta) ? $meta : [];
    }

    public static function kind(Asset $asset): ?string
    {
        $kind = self::meta($asset)['kind'] ?? null;

        return is_string($kind) ? $kind : null;
    }

    public static function isFinal(Asset $asset): bool
    {
        return $asset->type === AssetType::Render && $asset->scene_key === null && self::kind($asset) === self::KIND_FINAL;
    }

    public static function fileExists(Asset $asset): bool
    {
        return $asset->disk === self::DISK && self::disk()->exists($asset->path);
    }

    /**
     * @return list<array{disk: string, path: string}>
     */
    private function removeOthers(Video $video, string $sceneKey, Asset $created): array
    {
        $old = Asset::query()
            ->where('video_id', $video->getKey())
            ->where('type', AssetType::Render)
            ->where('scene_key', $sceneKey)
            ->whereKeyNot($created->getKey())
            ->get();

        $removed = $old->map(fn (Asset $asset): array => ['disk' => $asset->disk, 'path' => $asset->path])->values()->all();
        $old->each(fn (Asset $asset): ?bool => $asset->delete());

        return $removed;
    }
}
