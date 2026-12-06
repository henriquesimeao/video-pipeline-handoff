<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Animation;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Download of an animation file of the library (decision 107). Registered as an authenticated panel route
 * (`filament.admin.media.animation`, `/admin/media/animations/{animation}`), so only the signed-in user reaches it.
 *
 * The URL carries the animation id, never the disk path. The file is sent as an attachment named `<key>.json` or
 * `<key>.lottie`, with the content type of its format and `nosniff`: the panel never renders it inline. A missing file
 * is a 404; soft-deleted animations can still be downloaded (the route binding includes them).
 */
final class AnimationMediaController extends Controller
{
    public const string ROUTE = 'filament.admin.media.animation';

    public function __invoke(Animation $animation): BinaryFileResponse
    {
        $disk = Storage::disk($animation->disk);

        abort_unless($disk->exists($animation->path), 404);

        return response()->download(
            $disk->path($animation->path),
            $animation->key.'.'.$animation->format->extension(),
            [
                'Content-Type' => $animation->format->mimeType(),
                'Cache-Control' => 'private, max-age=3600',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public static function url(Animation $animation): string
    {
        return route(self::ROUTE, ['animation' => $animation->getKey()]);
    }
}
