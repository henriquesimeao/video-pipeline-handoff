<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AssetType;
use App\Models\Asset;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Streams a media asset to the panel: scene audio and narration (`audio`, WAV) and the background track (`music`,
 * MP3) for the `<audio>` players, and scene images (`visual`, JPEG/PNG) for the previews. Registered as an
 * authenticated panel route (`filament.admin.media.asset`, `/admin/media/assets/{asset}`), so only the signed-in
 * user reaches it.
 *
 * Any other asset type, an image whose format is not JPEG or PNG, or a file missing from its disk is a 404. The
 * response is a file response, so the browser can seek (HTTP Range → 206). Disk paths are never exposed: the URL
 * carries the asset id. The content type is fixed per type (never read from the file), with `nosniff`.
 */
final class AssetMediaController extends Controller
{
    public const string ROUTE = 'filament.admin.media.asset';

    /** Image formats served, by the extension the image assets are written with. */
    private const array IMAGE_TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];

    /** Track formats served, by extension (the configured format is `mp3_48000_192`). */
    private const array MUSIC_TYPES = ['mp3' => 'audio/mpeg', 'opus' => 'audio/ogg'];

    public function __invoke(Asset $asset): BinaryFileResponse
    {
        $contentType = self::contentType($asset);
        $disk = Storage::disk($asset->disk);

        abort_unless($contentType !== null && $disk->exists($asset->path), 404);

        return response()->file($disk->path($asset->path), [
            'Content-Type' => $contentType,
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function url(Asset $asset): string
    {
        return route(self::ROUTE, ['asset' => $asset->getKey()]);
    }

    /**
     * Whether the route serves the asset's type (the file may still be missing).
     */
    public static function serves(Asset $asset): bool
    {
        return self::contentType($asset) !== null;
    }

    private static function contentType(Asset $asset): ?string
    {
        $extension = strtolower(pathinfo($asset->path, PATHINFO_EXTENSION));

        return match ($asset->type) {
            AssetType::Audio => 'audio/wav',
            AssetType::Music => self::MUSIC_TYPES[$extension] ?? null,
            AssetType::Visual => self::IMAGE_TYPES[$extension] ?? null,
            default => null,
        };
    }
}
