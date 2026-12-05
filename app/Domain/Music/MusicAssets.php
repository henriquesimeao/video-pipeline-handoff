<?php

declare(strict_types=1);

namespace App\Domain\Music;

use App\Enums\AssetType;
use App\Models\Asset;
use App\Models\Channel;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The `music` asset of a video (one per video, `scene_key` null) and its files on disk `local`,
 * content-addressed: `music/<input_hash>/<ulid>.<ext>`.
 *
 * Reuse is limited to the videos of the same channel: a track generated for one video of the channel backs every
 * later video of that channel with the same input hash (no call, no cost). A candidate is reused only when its file
 * is on disk and its sha256 equals `assets.checksum` (a truncated or replaced file is never reused). A reused asset
 * points to the original file, with `meta.reused_from_asset_id` = the asset that was actually generated. A file is
 * deleted only when no asset references it any more.
 *
 * Accepted risk (review L2): two videos of a channel started at the same time both miss the reuse and both pay for
 * the same track; the second asset simply wins for later videos. Serialising generation per channel is not worth it
 * for one track of about US$ 0,37.
 *
 * Meta: `prompt`, `model`, `length_ms`, `format`, `mime`, `request_id`, `billed_credits`, `ledger_id` (the
 * `cost_ledger` row of this generation; null when the cost is not recorded yet, and on reused assets),
 * `reused_from_asset_id`.
 */
final class MusicAssets
{
    public const string DISK = 'local';

    /** Newest assets with the same hash checked for a file on disk before giving up on reuse. */
    private const int MAX_REUSE_CANDIDATES = 20;

    public static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /**
     * A music asset of a video of `$channel` with that input hash and an intact file on disk: the video's own first,
     * then the newest of the channel.
     */
    public function findReusable(string $inputHash, Channel $channel, ?Video $video = null): ?Asset
    {
        if ($video !== null) {
            $own = $this->current($video);
            if ($own !== null && $own->input_hash === $inputHash && $this->fileIntact($own)) {
                return $own;
            }
        }

        $candidates = Asset::query()
            ->where('type', AssetType::Music)
            ->where('input_hash', $inputHash)
            ->whereIn('video_id', fn (Builder $query): Builder => $query
                ->select('videos.id')
                ->from('videos')
                ->join('script_revisions', 'script_revisions.id', '=', 'videos.script_revision_id')
                ->join('scripts', 'scripts.id', '=', 'script_revisions.script_id')
                ->where('scripts.channel_id', $channel->getKey()))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_REUSE_CANDIDATES)
            ->get();

        return $candidates->first(fn (Asset $asset): bool => $this->fileIntact($asset));
    }

    /**
     * The video's current music asset (newest row), if any.
     */
    public function current(Video $video): ?Asset
    {
        return Asset::query()
            ->where('video_id', $video->getKey())
            ->where('type', AssetType::Music)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Writes a new track file under the input hash.
     *
     * @return array{path: string, checksum: string}
     *
     * @throws RuntimeException when the file cannot be written whole
     */
    public function write(string $inputHash, string $bytes, string $extension): array
    {
        $path = "music/{$inputHash}/".Str::lower((string) Str::ulid()).".{$extension}";
        $disk = self::disk();

        if ($disk->put($path, $bytes) !== true || $disk->size($path) !== strlen($bytes)) {
            $disk->delete($path);

            throw new RuntimeException('Cannot write the music file.');
        }

        return ['path' => $path, 'checksum' => hash('sha256', $bytes)];
    }

    /**
     * Creates the video's music asset and deletes its previous music rows. Call inside a transaction, then pass the
     * result to {@see deleteUnreferencedFiles()} after it commits.
     *
     * @param  array<string, mixed>  $meta
     * @return list<array{disk: string, path: string}> files of the removed rows
     */
    public function attach(Video $video, PipelineStep $step, string $inputHash, string $path, string $checksum, array $meta): array
    {
        $created = Asset::query()->create([
            'video_id' => $video->getKey(),
            'pipeline_step_id' => $step->getKey(),
            'type' => AssetType::Music,
            'scene_key' => null,
            'disk' => self::DISK,
            'path' => $path,
            'meta' => $meta,
            'checksum' => $checksum,
            'input_hash' => $inputHash,
        ]);

        $old = Asset::query()
            ->where('video_id', $video->getKey())
            ->where('type', AssetType::Music)
            ->whereKeyNot($created->getKey())
            ->get();

        $removed = $old->map(fn (Asset $asset): array => ['disk' => $asset->disk, 'path' => $asset->path])->values()->all();
        $old->each(fn (Asset $asset): ?bool => $asset->delete());

        return $removed;
    }

    /**
     * The video's asset pointing to `$source`'s file (no new file).
     *
     * @return list<array{disk: string, path: string}> files of the video's removed rows
     */
    public function attachReused(Video $video, PipelineStep $step, Asset $source): array
    {
        $meta = self::meta($source);
        $meta['reused_from_asset_id'] = self::rootId($source);
        $meta['ledger_id'] = null;

        return $this->attach($video, $step, (string) $source->input_hash, $source->path, $source->checksum, $meta);
    }

    /**
     * @param  list<array{disk: string, path: string}>  $files
     */
    public function deleteUnreferencedFiles(array $files): void
    {
        foreach ($files as $file) {
            if (! Asset::query()->where('disk', $file['disk'])->where('path', $file['path'])->exists()) {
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

    /**
     * The asset's file is on disk `local` and its sha256 (streamed, constant memory) equals `assets.checksum`.
     */
    private function fileIntact(Asset $asset): bool
    {
        if ($asset->disk !== self::DISK || ! self::disk()->exists($asset->path)) {
            return false;
        }

        $stream = self::disk()->readStream($asset->path);
        if (! is_resource($stream)) {
            return false;
        }

        try {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);

            return hash_equals($asset->checksum, hash_final($context));
        } finally {
            fclose($stream);
        }
    }
}
