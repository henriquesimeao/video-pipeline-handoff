<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use App\Enums\AssetType;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The `audio` and `alignment` assets of a video's scenes (one pair per scene) and their reuse (decisions 56, 63).
 *
 * Scene files are content-addressed by the request's input hash, so the same files can back the assets of several
 * videos: a reused pair points to the files of an earlier one, with `meta.reused_from_asset_id` = the audio asset that
 * was actually generated (always the original, never another reuse). Rows are replaced when a scene is redone; a
 * file is deleted only when no asset row references it any more.
 *
 * Audio meta: `duration_ms`, `sample_rate`, `request_id`, `billed_characters`, `billed_credits`, `model_id`,
 * `reused_from_asset_id` (nullable), `cost_ledger_id` (the `cost_ledger` row of this generation; null when reused or
 * not recorded yet). Alignment meta: `has_alignment`.
 */
final class SceneAudioAssets
{
    /** Newest audio assets with the same hash checked for files on disk before giving up on reuse. */
    private const int MAX_REUSE_CANDIDATES = 20;

    /**
     * A pair with that input hash whose files are on disk: the video's own pair first (nothing to copy), then the
     * newest pair of any video.
     */
    public function findReusable(string $inputHash, ?Video $video = null, ?string $sceneKey = null): ?SceneAssetPair
    {
        if ($video !== null && $sceneKey !== null) {
            $own = $this->pairFor($video, $sceneKey);
            if ($own !== null && $own->audio->input_hash === $inputHash && $this->filesExist($own)) {
                return $own;
            }
        }

        $candidates = Asset::query()
            ->where('type', AssetType::Audio)
            ->where('input_hash', $inputHash)
            ->whereNotNull('scene_key')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_REUSE_CANDIDATES)
            ->get();

        foreach ($candidates as $audio) {
            $alignment = Asset::query()
                ->where('type', AssetType::Alignment)
                ->where('video_id', $audio->video_id)
                ->where('scene_key', $audio->scene_key)
                ->where('input_hash', $inputHash)
                ->latest('created_at')
                ->first();

            $pair = $alignment === null ? null : new SceneAssetPair($audio, $alignment);
            if ($pair !== null && $this->filesExist($pair)) {
                return $pair;
            }
        }

        return null;
    }

    /**
     * The video's current pair for a scene (newest rows), or null when either asset is missing.
     */
    public function pairFor(Video $video, string $sceneKey): ?SceneAssetPair
    {
        $audio = $this->latest($video, $sceneKey, AssetType::Audio);
        $alignment = $this->latest($video, $sceneKey, AssetType::Alignment);

        return $audio !== null && $alignment !== null ? new SceneAssetPair($audio, $alignment) : null;
    }

    public function latest(Video $video, string $sceneKey, AssetType $type): ?Asset
    {
        return Asset::query()
            ->where('video_id', $video->getKey())
            ->where('scene_key', $sceneKey)
            ->where('type', $type)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Creates the video's pair for a scene and deletes the video's previous audio/alignment rows of that scene.
     * Call inside a transaction; then pass the result to {@see deleteUnreferencedFiles()} after it commits.
     *
     * @param  array{path: string, checksum: string, meta: array<string, mixed>}  $audio
     * @param  array{path: string, checksum: string, meta: array<string, mixed>}  $alignment
     * @return list<array{disk: string, path: string}> files of the removed rows
     */
    public function attach(Video $video, PipelineStep $step, string $sceneKey, string $inputHash, array $audio, array $alignment): array
    {
        $created = [];
        foreach ([[AssetType::Audio, $audio], [AssetType::Alignment, $alignment]] as [$type, $file]) {
            $created[] = Asset::query()->create([
                'video_id' => $video->getKey(),
                'pipeline_step_id' => $step->getKey(),
                'type' => $type,
                'scene_key' => $sceneKey,
                'disk' => SceneAudioFiles::DISK,
                'path' => $file['path'],
                'meta' => $file['meta'],
                'checksum' => $file['checksum'],
                'input_hash' => $inputHash,
            ])->getKey();
        }

        $old = Asset::query()
            ->where('video_id', $video->getKey())
            ->where('scene_key', $sceneKey)
            ->whereIn('type', [AssetType::Audio, AssetType::Alignment])
            ->whereKeyNot($created)
            ->get();

        $removed = $old->map(fn (Asset $asset): array => ['disk' => $asset->disk, 'path' => $asset->path])->values()->all();
        $old->each(fn (Asset $asset): ?bool => $asset->delete());

        return $removed;
    }

    /**
     * A reused pair for `$video`: rows pointing to `$source`'s files, with `reused_from_asset_id` set.
     *
     * @return list<array{disk: string, path: string}> files of the video's removed rows
     */
    public function attachReused(Video $video, PipelineStep $step, string $sceneKey, SceneAssetPair $source): array
    {
        $audioMeta = self::meta($source->audio);
        $audioMeta['reused_from_asset_id'] = self::rootId($source->audio);
        // A reused pair costs nothing of its own.
        $audioMeta['cost_ledger_id'] = null;

        return $this->attach($video, $step, $sceneKey, (string) $source->audio->input_hash, [
            'path' => $source->audio->path,
            'checksum' => $source->audio->checksum,
            'meta' => $audioMeta,
        ], [
            'path' => $source->alignment->path,
            'checksum' => $source->alignment->checksum,
            'meta' => self::meta($source->alignment),
        ]);
    }

    /**
     * Deletes files that no asset row references any more (files shared by other videos stay).
     *
     * @param  list<array{disk: string, path: string}>  $files
     */
    public function deleteUnreferencedFiles(array $files): void
    {
        foreach ($files as $file) {
            $referenced = Asset::query()->where('disk', $file['disk'])->where('path', $file['path'])->exists();

            if (! $referenced) {
                SceneAudioFiles::disk()->delete($file['path']);
            }
        }
    }

    /**
     * When the audio behind an asset was generated: the original asset's creation (decision 63: request ids older
     * than 2 hours are not sent for stitching).
     */
    public function generatedAt(Asset $audio): ?CarbonInterface
    {
        $rootId = self::rootId($audio);
        $root = $rootId === $audio->getKey() ? $audio : Asset::query()->find($rootId);
        $createdAt = $root?->created_at;

        return $createdAt instanceof CarbonInterface ? CarbonImmutable::instance($createdAt) : null;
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

    private static function rootId(Asset $audio): string
    {
        $reusedFrom = self::meta($audio)['reused_from_asset_id'] ?? null;

        return is_string($reusedFrom) && $reusedFrom !== '' ? $reusedFrom : (string) $audio->getKey();
    }

    private function filesExist(SceneAssetPair $pair): bool
    {
        $disk = SceneAudioFiles::disk();

        return $pair->audio->disk === SceneAudioFiles::DISK && $pair->alignment->disk === SceneAudioFiles::DISK
            && $disk->exists($pair->audio->path) && $disk->exists($pair->alignment->path);
    }
}
