<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Enums\AssetType;
use App\Enums\Renderer as RendererName;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * The `render` assets of a video (decisions 92, 102), on disk `local`:
 *
 * - one per scene and engine (`scene_key` = scene id, `input_hash` = {@see PlannedScene::$inputHash}): the intermediate
 *   MP4 `renders/<video_id>/scenes/<scene_id>/<input_hash>/scene.mp4`. Meta: `kind` `scene`, `engine`, `input_hash`,
 *   `frames`, `fps`, `duration_ms`, `size_bytes`, `template`, `render_id`, `render_seconds` (service start → done),
 *   `reused_from_asset_id` (nullable). A scene with the same input hash in another video of the channel reuses the
 *   file (the hash has the channel id and the engine, so reuse never crosses engines). A video keeps one scene render
 *   per engine: the official one and the comparison's;
 * - the final video (`scene_key` null, `meta.kind` `final`): `renders/<video_id>/final/<ulid>.mp4`. Meta: `engine`,
 *   `duration_ms`, `size_bytes`, `frames`, `loudness` (`integrated`, `true_peak`, `lra`), `normalization_type`,
 *   `warnings`, `video` (codec, profile, size, fps, GOP), `render_id`, `render_seconds`, `assembly_seconds`;
 * - the comparison final (`scene_key` null, `meta.kind` `comparison`, decision 102): the same video rendered with the
 *   other engine, same meta as a final. It never counts as the video's final ({@see final()}).
 *
 * Rows without `meta.engine` (rendered before T16) are HyperFrames. Rows are replaced when a scene, the final video
 * or the comparison is rendered again; a file is deleted only when no asset row references it any more (scene files
 * are shared by reuse). Render steps have no cost: no ledger rows.
 */
final class RenderAssets
{
    public const string DISK = 'local';

    public const string KIND_SCENE = 'scene';

    public const string KIND_FINAL = 'final';

    public const string KIND_COMPARISON = 'comparison';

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
     * The video's current render of a scene with the engine (newest row); null engine = the video's renderer.
     */
    public function scene(Video $video, string $sceneKey, ?RendererName $engine = null): ?Asset
    {
        $engine ??= $video->renderer;

        return $this->sceneRows($video, $sceneKey)->first(fn (Asset $asset): bool => self::engine($asset) === $engine);
    }

    /**
     * The video's final render (newest row), if any. The comparison final is never it.
     */
    public function final(Video $video): ?Asset
    {
        return $this->finalRows($video)->first(fn (Asset $asset): bool => self::kind($asset) !== self::KIND_COMPARISON);
    }

    /**
     * The video's comparison final (decision 102), if any.
     */
    public function comparison(Video $video): ?Asset
    {
        return $this->finalRows($video)->first(fn (Asset $asset): bool => self::kind($asset) === self::KIND_COMPARISON);
    }

    /**
     * Creates the video's render asset of a scene and deletes its previous render rows of that scene and engine
     * (`meta.engine`). Call inside a transaction; pass the result to {@see deleteUnreferencedFiles()} after it commits.
     *
     * @param  array<string, mixed>  $meta  with `engine`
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
     * A reused scene render for `$video`: a row pointing to `$source`'s file (same engine, same meta).
     *
     * @return list<array{disk: string, path: string}>
     */
    public function attachReused(Video $video, PipelineStep $step, Asset $source): array
    {
        $meta = self::meta($source);
        $reusedFrom = $meta['reused_from_asset_id'] ?? null;
        $meta['reused_from_asset_id'] = is_string($reusedFrom) && $reusedFrom !== '' ? $reusedFrom : (string) $source->getKey();
        $meta['engine'] = self::engine($source)->value;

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
     * Creates the video's final render asset (`$kind` {@see KIND_FINAL}) or its comparison final
     * ({@see KIND_COMPARISON}) and deletes its previous rows of the same kind. Call inside a transaction; pass the
     * result to {@see deleteUnreferencedFiles()} after it commits (the old files are kept until then).
     *
     * @param  array<string, mixed>  $meta
     * @return list<array{disk: string, path: string}>
     */
    public function attachFinal(Video $video, PipelineStep $step, string $path, string $checksum, array $meta, string $kind = self::KIND_FINAL): array
    {
        $created = Asset::query()->create([
            'video_id' => $video->getKey(),
            'pipeline_step_id' => $step->getKey(),
            'type' => AssetType::Render,
            'scene_key' => null,
            'disk' => self::DISK,
            'path' => $path,
            'meta' => [...$meta, 'kind' => $kind],
            'checksum' => $checksum,
            'input_hash' => null,
        ]);

        $comparison = $kind === self::KIND_COMPARISON;
        $old = $this->finalRows($video)
            ->filter(fn (Asset $asset): bool => ! $asset->is($created) && (self::kind($asset) === self::KIND_COMPARISON) === $comparison)
            ->values();

        $removed = $old->map(fn (Asset $asset): array => ['disk' => $asset->disk, 'path' => $asset->path])->values()->all();
        $old->each(fn (Asset $asset): ?bool => $asset->delete());

        return $removed;
    }

    /**
     * «Tornar oficial» (decision 102): the comparison becomes the final and the final the comparison. Call inside a
     * transaction.
     */
    public function swapFinals(Asset $final, Asset $comparison): void
    {
        $final->forceFill(['meta' => [...self::meta($final), 'kind' => self::KIND_COMPARISON]])->save();
        $comparison->forceFill(['meta' => [...self::meta($comparison), 'kind' => self::KIND_FINAL]])->save();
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

    /**
     * Engine of a render asset (`meta.engine`); HyperFrames for the renders made before T16.
     */
    public static function engine(Asset $asset): RendererName
    {
        $engine = self::meta($asset)['engine'] ?? null;

        return is_string($engine) ? (RendererName::tryFrom($engine) ?? RendererName::HyperFrames) : RendererName::HyperFrames;
    }

    public static function isFinal(Asset $asset): bool
    {
        return $asset->type === AssetType::Render && $asset->scene_key === null && self::kind($asset) === self::KIND_FINAL;
    }

    public static function isComparison(Asset $asset): bool
    {
        return $asset->type === AssetType::Render && $asset->scene_key === null && self::kind($asset) === self::KIND_COMPARISON;
    }

    public static function fileExists(Asset $asset): bool
    {
        return $asset->disk === self::DISK && self::disk()->exists($asset->path);
    }

    /**
     * The video's render rows of a scene, newest first.
     *
     * @return Collection<int, Asset>
     */
    private function sceneRows(Video $video, string $sceneKey): Collection
    {
        return Asset::query()
            ->where('video_id', $video->getKey())
            ->where('type', AssetType::Render)
            ->where('scene_key', $sceneKey)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->toBase();
    }

    /**
     * The video's render rows without scene (finals and comparisons), newest first.
     *
     * @return Collection<int, Asset>
     */
    private function finalRows(Video $video): Collection
    {
        return Asset::query()
            ->where('video_id', $video->getKey())
            ->where('type', AssetType::Render)
            ->whereNull('scene_key')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->toBase();
    }

    /**
     * Removes the video's other render rows of the scene with the same engine as `$created`.
     *
     * @return list<array{disk: string, path: string}>
     */
    private function removeOthers(Video $video, string $sceneKey, Asset $created): array
    {
        $engine = self::engine($created);
        $old = $this->sceneRows($video, $sceneKey)
            ->filter(fn (Asset $asset): bool => ! $asset->is($created) && self::engine($asset) === $engine)
            ->values();

        $removed = $old->map(fn (Asset $asset): array => ['disk' => $asset->disk, 'path' => $asset->path])->values()->all();
        $old->each(fn (Asset $asset): ?bool => $asset->delete());

        return $removed;
    }
}
