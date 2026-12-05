<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AssetType;
use App\Models\Asset;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Streams an audio asset to the panel's `<audio>` player. Registered as an authenticated panel route
 * (`filament.admin.media.asset`, `/admin/media/assets/{asset}`), so only the signed-in user reaches it.
 *
 * Only `audio` assets are served; anything else, or a file missing from its disk, is a 404. The response is a file
 * response, so the browser can seek (HTTP Range → 206). Disk paths are never exposed: the URL carries the asset id.
 */
final class AssetMediaController extends Controller
{
    public const string ROUTE = 'filament.admin.media.asset';

    public function __invoke(Asset $asset): BinaryFileResponse
    {
        $disk = Storage::disk($asset->disk);

        abort_unless($asset->type === AssetType::Audio && $disk->exists($asset->path), 404);

        return response()->file($disk->path($asset->path), [
            'Content-Type' => 'audio/wav',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function url(Asset $asset): string
    {
        return route(self::ROUTE, ['asset' => $asset->getKey()]);
    }
}
