<?php

declare(strict_types=1);

namespace App\Domain\Thumbnails;

use App\Domain\Visuals\Gemini\GeneratedImage;
use App\Domain\Visuals\ImagePrompt;
use App\Domain\Visuals\ImageSlot;
use App\Domain\Visuals\SceneImageAssets;
use App\Enums\AssetType;
use App\Enums\ThumbnailLayout;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The `thumbnail` assets of a video (decision 99), on disk `local` under `thumbnails/<video_id>/`, never with a
 * `scene_key`:
 *
 * - the **art** (`meta.kind` `art`): the Gemini background, `thumbnails/<video_id>/art/<ulid>.jpg`, with the same meta
 *   as a scene image (prompt, model, aspect ratio, size, width, height, mime type, `reused_from_asset_id`,
 *   `cost_ledger_ids`, `usage`) and its `input_hash`. Reused across videos exactly like scene images (same channel,
 *   same prompt, file on disk; decisions 56, 84): a reused art points to the first video's file. One art row per
 *   video; a new one replaces it, and a file is deleted only when no asset row references it any more.
 * - the three **options** (`meta.kind` `option`): `layout`, `text`, `text_source` (`seo`, `title` or `edited`),
 *   `art_asset_id`, `width`, `height`, `mime`, `bytes`, `run_id`; files `thumbnails/<video_id>/options/<run>-….png`
 *   (or `.jpg` above 2 MB). No `input_hash`: options are recomposed, never reused.
 *
 * As an {@see ImageSlot} it is the art's slot for the shared image generation.
 */
final class ThumbnailAssets implements ImageSlot
{
    public const string DISK = 'local';

    public const string KIND_ART = 'art';

    public const string KIND_OPTION = 'option';

    public const string TEXT_FROM_SEO = 'seo';

    public const string TEXT_FROM_TITLE = 'title';

    public const string TEXT_EDITED = 'edited';

    /** Newest arts with the same hash checked for a file on disk before giving up on reuse. */
    private const int MAX_REUSE_CANDIDATES = 20;

    public function __construct(private readonly SceneImageAssets $images) {}

    public static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    public static function directory(Video|string $video): string
    {
        return 'thumbnails/'.($video instanceof Video ? $video->getKey() : $video);
    }

    public function meta(): array
    {
        return ['kind' => self::KIND_ART];
    }

    public function findReusable(string $inputHash, Video $video): ?Asset
    {
        $own = $video->exists ? $this->art($video) : null;
        if ($own !== null && $own->input_hash === $inputHash && $this->fileExists($own)) {
            return $own;
        }

        $candidates = $this->arts()
            ->where('input_hash', $inputHash)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_REUSE_CANDIDATES)
            ->get();

        return $candidates->first(fn (Asset $asset): bool => $this->fileExists($asset));
    }

    /**
     * @throws RuntimeException when the file cannot be written
     */
    public function write(Video $video, ImagePrompt $prompt, GeneratedImage $image): string
    {
        $path = self::directory($video).'/art/'.Str::lower((string) Str::ulid()).'.'.$image->extension();

        if (! self::disk()->put($path, $image->bytes)) {
            throw new RuntimeException('Cannot write the thumbnail art.');
        }

        return $path;
    }

    public function attach(Video $video, PipelineStep $step, string $inputHash, string $path, string $checksum, array $meta): array
    {
        $created = Asset::query()->create([
            'video_id' => $video->getKey(),
            'pipeline_step_id' => $step->getKey(),
            'type' => AssetType::Thumbnail,
            'scene_key' => null,
            'disk' => self::DISK,
            'path' => $path,
            'meta' => [...$meta, 'kind' => self::KIND_ART],
            'checksum' => $checksum,
            'input_hash' => $inputHash,
        ]);

        $old = $this->arts()->where('video_id', $video->getKey())->whereKeyNot($created->getKey())->get();
        $removed = $old->map(fn (Asset $asset): array => ['disk' => $asset->disk, 'path' => $asset->path])->values()->all();
        $old->each(fn (Asset $asset): ?bool => $asset->delete());

        return $removed;
    }

    public function attachReused(Video $video, PipelineStep $step, Asset $source): array
    {
        $meta = SceneImageAssets::meta($source);
        $reusedFrom = $meta['reused_from_asset_id'] ?? null;
        $meta['reused_from_asset_id'] = is_string($reusedFrom) && $reusedFrom !== '' ? $reusedFrom : (string) $source->getKey();
        $meta['cost_ledger_ids'] = [];
        $meta['usage'] = null;
        unset($meta['cost_ledger_id']);

        return $this->attach($video, $step, (string) $source->input_hash, $source->path, $source->checksum, $meta);
    }

    /**
     * The video's current art (newest row), if any.
     */
    public function art(Video $video): ?Asset
    {
        return $this->arts()
            ->where('video_id', $video->getKey())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The video's art when its file is on disk.
     */
    public function usableArt(Video $video): ?Asset
    {
        $art = $this->art($video);

        return $art !== null && $this->fileExists($art) ? $art : null;
    }

    /**
     * The video's options, in layout order (left, bottom, center).
     *
     * @return list<Asset>
     */
    public function options(Video $video): array
    {
        $order = array_flip(array_map(static fn (ThumbnailLayout $layout): string => $layout->value, ThumbnailLayout::cases()));

        return Asset::query()
            ->where('video_id', $video->getKey())
            ->where('type', AssetType::Thumbnail)
            ->whereNull('scene_key')
            ->where('meta->kind', self::KIND_OPTION)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->sortBy(fn (Asset $asset): int => $order[self::layoutOf($asset)->value ?? ''] ?? PHP_INT_MAX)
            ->values()
            ->all();
    }

    public static function isOption(Asset $asset): bool
    {
        return $asset->type === AssetType::Thumbnail && (SceneImageAssets::meta($asset)['kind'] ?? null) === self::KIND_OPTION;
    }

    public static function layoutOf(Asset $asset): ?ThumbnailLayout
    {
        $layout = SceneImageAssets::meta($asset)['layout'] ?? null;

        return is_string($layout) ? ThumbnailLayout::tryFrom($layout) : null;
    }

    /**
     * The text an option was composed with, and where it came from.
     *
     * @return array{text: string, source: string}|null
     */
    public static function textOf(Asset $asset): ?array
    {
        $meta = SceneImageAssets::meta($asset);
        $text = $meta['text'] ?? null;
        $source = $meta['text_source'] ?? null;

        return is_string($text) ? ['text' => $text, 'source' => is_string($source) ? $source : self::TEXT_FROM_SEO] : null;
    }

    /**
     * @return Builder<Asset>
     */
    private function arts(): Builder
    {
        return Asset::query()
            ->where('type', AssetType::Thumbnail)
            ->whereNull('scene_key')
            ->where('meta->kind', self::KIND_ART);
    }

    private function fileExists(Asset $asset): bool
    {
        return $asset->disk === self::DISK && self::disk()->exists($asset->path);
    }

    /**
     * See {@see SceneImageAssets::deleteUnreferencedFiles()}.
     *
     * @param  list<array{disk: string, path: string}>  $files
     */
    public function deleteUnreferencedFiles(array $files): void
    {
        $this->images->deleteUnreferencedFiles($files);
    }
}
