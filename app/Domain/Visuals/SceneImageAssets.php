<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Visuals\Gemini\GeminiUsage;
use App\Domain\Visuals\Gemini\GeneratedImage;
use App\Enums\AssetType;
use App\Models\Asset;
use App\Models\CharacterClip;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Scene image files and their `visual` assets (one per scene and video), with reuse by input hash (decision 56).
 *
 * Files are content-addressed on disk `local`: `images/<input_hash>/<ulid>.png` (`.jpg` when Gemini answers with a
 * JPEG), so the same file can back the assets of several videos. A reused asset points to the file of an earlier
 * one, with `meta.reused_from_asset_id` = the asset that was actually generated (always the original). Rows are
 * replaced when a scene is redone; a file is deleted only when no asset row references it any more.
 *
 * Meta: `prompt` (final text sent), `model`, `aspect_ratio`, `image_size`, `width`, `height`, `mime_type`,
 * `source_type` (`ai_image`, `ai_video`, `stock`), `reused_from_asset_id` (nullable), `cost_ledger_ids` (the
 * `cost_ledger` rows of this generation, up to three by token price — decision 88; empty for a reused asset, or
 * while the cost could not be recorded) and `usage` (the parsed tokens, {@see GeminiUsage::toArray()}, with
 * `estimated`; null for a reused asset). Assets created before decision 88 have a single `cost_ledger_id` instead;
 * {@see ledgerIds()} reads both.
 *
 * The hash includes the channel id (decision 84), so reuse never crosses channels.
 *
 * Accepted risk (review L1): reuse checks that the file exists, then attaches a new row to it. If, in between, the
 * last other row of that file is replaced and its file deleted ({@see deleteUnreferencedFiles()}), the new row points
 * to a missing file. The next run of the scene does not reuse it (the file is checked) and generates again.
 */
final class SceneImageAssets
{
    public const string DISK = 'local';

    /** Newest assets with the same hash checked for a file on disk before giving up on reuse. */
    private const int MAX_REUSE_CANDIDATES = 20;

    public static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /**
     * Writes the image under a new ULID and returns its path.
     *
     * @throws RuntimeException when the file cannot be written
     */
    public function write(ImagePrompt $prompt, GeneratedImage $image): string
    {
        $path = 'images/'.$prompt->inputHash().'/'.Str::lower((string) Str::ulid()).'.'.$image->extension();

        if (! self::disk()->put($path, $image->bytes)) {
            throw new RuntimeException("Cannot write the image of scene {$prompt->sceneId}.");
        }

        return $path;
    }

    /**
     * An asset with that input hash whose file is on disk: the video's own asset of the scene first, then the newest
     * of any video.
     */
    public function findReusable(string $inputHash, ?Video $video = null, ?string $sceneKey = null): ?Asset
    {
        if ($video !== null && $sceneKey !== null) {
            $own = $this->latest($video, $sceneKey);
            if ($own !== null && $own->input_hash === $inputHash && $this->fileExists($own)) {
                return $own;
            }
        }

        $candidates = Asset::query()
            ->where('type', AssetType::Visual)
            ->where('input_hash', $inputHash)
            ->whereNotNull('scene_key')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_REUSE_CANDIDATES)
            ->get();

        return $candidates->first(fn (Asset $asset): bool => $this->fileExists($asset));
    }

    /**
     * The video's current image asset of a scene (newest row).
     */
    public function latest(Video $video, string $sceneKey): ?Asset
    {
        return Asset::query()
            ->where('video_id', $video->getKey())
            ->where('scene_key', $sceneKey)
            ->where('type', AssetType::Visual)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Creates the video's image asset of a scene and deletes the video's previous image rows of that scene. Call
     * inside a transaction; then pass the result to {@see deleteUnreferencedFiles()} after it commits.
     *
     * @param  array<string, mixed>  $meta
     * @return list<array{disk: string, path: string}> files of the removed rows
     */
    public function attach(Video $video, PipelineStep $step, string $sceneKey, string $inputHash, string $path, string $checksum, array $meta): array
    {
        $created = Asset::query()->create([
            'video_id' => $video->getKey(),
            'pipeline_step_id' => $step->getKey(),
            'type' => AssetType::Visual,
            'scene_key' => $sceneKey,
            'disk' => self::DISK,
            'path' => $path,
            'meta' => $meta,
            'checksum' => $checksum,
            'input_hash' => $inputHash,
        ]);

        $old = Asset::query()
            ->where('video_id', $video->getKey())
            ->where('scene_key', $sceneKey)
            ->where('type', AssetType::Visual)
            ->whereKeyNot($created->getKey())
            ->get();

        $removed = $old->map(fn (Asset $asset): array => ['disk' => $asset->disk, 'path' => $asset->path])->values()->all();
        $old->each(fn (Asset $asset): ?bool => $asset->delete());

        return $removed;
    }

    /**
     * A reused asset for `$video`, pointing to `$source`'s file, with `reused_from_asset_id` set. `$extraMeta` is merged
     * last (e.g. the `kind`/`manual` of a character scene image, which must not be copied from the source).
     *
     * @param  array<string, mixed>  $extraMeta
     * @return list<array{disk: string, path: string}> files of the video's removed rows
     */
    public function attachReused(Video $video, PipelineStep $step, string $sceneKey, Asset $source, array $extraMeta = []): array
    {
        $meta = self::meta($source);
        $meta['reused_from_asset_id'] = self::rootId($source);
        $meta['cost_ledger_ids'] = [];
        $meta['usage'] = null;
        unset($meta['cost_ledger_id']);

        return $this->attach($video, $step, $sceneKey, (string) $source->input_hash, $source->path, $source->checksum, [...$meta, ...$extraMeta]);
    }

    /**
     * Deletes the video's image rows of a scene (the scene then has no image: the card of the narrator, T18f M1). Call
     * inside a transaction; then pass the result to {@see deleteUnreferencedFiles()} after it commits.
     *
     * @return list<array{disk: string, path: string}> files of the removed rows
     */
    public function detach(Video $video, string $sceneKey): array
    {
        $old = Asset::query()
            ->where('video_id', $video->getKey())
            ->where('scene_key', $sceneKey)
            ->where('type', AssetType::Visual)
            ->get();

        $removed = $old->map(fn (Asset $asset): array => ['disk' => $asset->disk, 'path' => $asset->path])->values()->all();
        $old->each(fn (Asset $asset): ?bool => $asset->delete());

        return $removed;
    }

    /**
     * The `cost_ledger` rows of the asset's own generation (M3: the cost is per generation, not per step):
     * `meta.cost_ledger_ids`, plus the single `meta.cost_ledger_id` of assets created before decision 88.
     *
     * @return list<string>
     */
    public static function ledgerIds(Asset $asset): array
    {
        $meta = self::meta($asset);
        $ids = is_array($meta['cost_ledger_ids'] ?? null) ? $meta['cost_ledger_ids'] : [];
        $ids[] = $meta['cost_ledger_id'] ?? null;

        return array_values(array_unique(array_filter($ids, static fn (mixed $id): bool => is_string($id) && $id !== '')));
    }

    /**
     * Stores the ids of the `cost_ledger` rows of the asset's generation in its meta.
     *
     * @param  list<string>  $ledgerIds
     */
    public function linkLedger(Asset $asset, array $ledgerIds): void
    {
        $meta = self::meta($asset);
        $meta['cost_ledger_ids'] = $ledgerIds;
        unset($meta['cost_ledger_id']);

        $asset->forceFill(['meta' => $meta])->save();
    }

    /**
     * Deletes files that no asset row references any more (files shared by other videos stay). A file of a character's
     * clip bank (decision 104: a character scene's asset points to the bank clip) is never deleted here.
     *
     * @param  list<array{disk: string, path: string}>  $files
     */
    public function deleteUnreferencedFiles(array $files): void
    {
        foreach ($files as $file) {
            if (Asset::query()->where('disk', $file['disk'])->where('path', $file['path'])->doesntExist()
                && CharacterClip::query()->where('disk', $file['disk'])->where('path', $file['path'])->doesntExist()) {
                Storage::disk($file['disk'])->delete($file['path']);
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

    private static function rootId(Asset $asset): string
    {
        $reusedFrom = self::meta($asset)['reused_from_asset_id'] ?? null;

        return is_string($reusedFrom) && $reusedFrom !== '' ? $reusedFrom : (string) $asset->getKey();
    }

    private function fileExists(Asset $asset): bool
    {
        return $asset->disk === self::DISK && self::disk()->exists($asset->path);
    }
}
