<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Characters\CharacterClips;
use App\Models\CharacterClip;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Streams a clip of a character's bank (decision 104) to the `<video>` previews of the panel. Registered as an
 * authenticated panel route (`filament.admin.media.character-clip`, `/admin/media/character-clips/{clip}`), so only
 * the signed-in user reaches it.
 *
 * The URL carries the clip id, never the disk path. The content type comes from the extension (MP4, MOV, WebM;
 * {@see CharacterClips::TYPES}), with `nosniff`. It is a file response, so the browser can seek (HTTP Range → 206).
 * A missing file or any other extension is a 404.
 */
final class CharacterClipMediaController extends Controller
{
    public const string ROUTE = 'filament.admin.media.character-clip';

    public function __invoke(CharacterClip $clip): BinaryFileResponse
    {
        $type = CharacterClips::TYPES[CharacterClips::extensionOf($clip->path) ?? ''] ?? null;
        $disk = Storage::disk($clip->disk);

        abort_unless($type !== null && $disk->exists($clip->path), 404);

        return response()->file($disk->path($clip->path), [
            'Content-Type' => $type,
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function url(CharacterClip $clip): string
    {
        return route(self::ROUTE, ['clip' => $clip->getKey()]);
    }
}
