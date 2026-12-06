<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Characters\CharacterClips;
use App\Domain\Render\RenderAssets;
use App\Enums\AssetType;
use App\Models\Asset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Streams a media asset to the panel: scene audio and narration (`audio`, WAV) and the background track (`music`,
 * MP3) for the `<audio>` players, scene images (`visual`, JPEG/PNG) for the previews, the bank clip of a character
 * scene (`visual` with `meta.kind` `clip`, MP4/MOV/WebM, decision 104) for its `<video>` preview, the thumbnail art and
 * options
 * (`thumbnail`, JPEG/PNG, decision 99), and the final video and the comparison final (`render` with `meta.kind`
 * `final` or `comparison`, decision 102; MP4) for the `<video>` players and the download link (`?download=1` → attachment).
 * Registered as an authenticated panel route (`filament.admin.media.asset`, `/admin/media/assets/{asset}`), so only
 * the signed-in user reaches it.
 *
 * Any other asset type (scene renders included), an image whose format is not JPEG or PNG, or a file missing from its
 * disk is a 404. The response is a file response, so the browser can seek (HTTP Range → 206). Disk paths are never
 * exposed: the URL carries the asset id. The content type is fixed per type (never read from the file), with `nosniff`.
 */
final class AssetMediaController extends Controller
{
    public const string ROUTE = 'filament.admin.media.asset';

    /** Image formats served, by the extension the image assets are written with. */
    private const array IMAGE_TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];

    /** Track formats served, by extension (the configured format is `mp3_48000_192`). */
    private const array MUSIC_TYPES = ['mp3' => 'audio/mpeg', 'opus' => 'audio/ogg'];

    public function __invoke(Request $request, Asset $asset): BinaryFileResponse
    {
        $contentType = self::contentType($asset);
        $disk = Storage::disk($asset->disk);

        abort_unless($contentType !== null && $disk->exists($asset->path), 404);

        $headers = [
            'Content-Type' => $contentType,
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($request->boolean('download')) {
            return response()->download($disk->path($asset->path), self::downloadName($asset), $headers);
        }

        return response()->file($disk->path($asset->path), $headers);
    }

    public static function url(Asset $asset): string
    {
        return route(self::ROUTE, ['asset' => $asset->getKey()]);
    }

    public static function downloadUrl(Asset $asset): string
    {
        return route(self::ROUTE, ['asset' => $asset->getKey(), 'download' => 1]);
    }

    /**
     * Whether the route serves the asset's type (the file may still be missing).
     */
    public static function serves(Asset $asset): bool
    {
        return self::contentType($asset) !== null;
    }

    /**
     * A character scene's bank clip (decision 104): a `visual` asset with `meta.kind` `clip`.
     */
    public static function isClip(?Asset $asset): bool
    {
        if ($asset === null) {
            return false;
        }

        $meta = $asset->getAttribute('meta');

        return $asset->type === AssetType::Visual && is_array($meta) && ($meta['kind'] ?? null) === 'clip';
    }

    private static function contentType(Asset $asset): ?string
    {
        $extension = strtolower(pathinfo($asset->path, PATHINFO_EXTENSION));

        return match ($asset->type) {
            AssetType::Audio => 'audio/wav',
            AssetType::Music => self::MUSIC_TYPES[$extension] ?? null,
            AssetType::Visual => self::IMAGE_TYPES[$extension] ?? (self::isClip($asset) ? (CharacterClips::TYPES[$extension] ?? null) : null),
            AssetType::Thumbnail => self::IMAGE_TYPES[$extension] ?? null,
            AssetType::Render => (RenderAssets::isFinal($asset) || RenderAssets::isComparison($asset)) && $extension === 'mp4' ? 'video/mp4' : null,
            default => null,
        };
    }

    /**
     * File name of a download: `video-<video id>.<ext>` (never the disk path).
     */
    private static function downloadName(Asset $asset): string
    {
        return sprintf('video-%s.%s', $asset->video_id, strtolower(pathinfo($asset->path, PATHINFO_EXTENSION)));
    }
}
