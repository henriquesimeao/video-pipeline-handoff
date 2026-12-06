<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CharacterImage;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves a reference image of a character (decision 100) to the panel: thumbnails and the large previews of the
 * character page. Registered as an authenticated panel route (`filament.admin.media.character-image`,
 * `/admin/media/character-images/{image}`), so only the signed-in user reaches it.
 *
 * The URL carries the image id, never the disk path. The content type comes from the stored MIME type, limited to
 * PNG, JPEG and WebP, with `nosniff`. A missing file (or any other stored type) is a 404.
 */
final class CharacterImageMediaController extends Controller
{
    public const string ROUTE = 'filament.admin.media.character-image';

    private const array TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    public function __invoke(CharacterImage $image): BinaryFileResponse
    {
        $disk = Storage::disk($image->disk);

        abort_unless(in_array($image->mime, self::TYPES, true) && $disk->exists($image->path), 404);

        return response()->file($disk->path($image->path), [
            'Content-Type' => $image->mime,
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function url(CharacterImage $image): string
    {
        return route(self::ROUTE, ['image' => $image->getKey()]);
    }
}
