<?php

declare(strict_types=1);

namespace App\Filament\Resources\Videos\Support;

use App\Domain\Costs\CostMath;
use App\Domain\Costs\UsdFormat;
use App\Enums\AssetType;
use App\Models\Asset;
use App\Models\Video;

/**
 * Display helpers of the video pages: durations, cost sums and the `<audio>` player.
 */
final class VideoFigures
{
    /**
     * Milliseconds as m:ss (`312400` → `5:12`); null stays null.
     */
    public static function duration(?int $milliseconds): ?string
    {
        if ($milliseconds === null) {
            return null;
        }

        $seconds = intdiv($milliseconds + 500, 1000);

        return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    /**
     * A `withSum()` aggregate (decimal string or null) as US$ with 4 decimals.
     */
    public static function usd(mixed $sum): string
    {
        return UsdFormat::usd(is_string($sum) && $sum !== '' ? $sum : CostMath::amount('0'), 4);
    }

    /**
     * Player for an audio asset streamed through the authenticated media route (never a disk path).
     */
    public static function player(?Asset $asset): ?string
    {
        if ($asset === null || $asset->type !== AssetType::Audio) {
            return null;
        }

        return sprintf(
            '<audio controls preload="none" style="max-width: 18rem; height: 2rem" src="%s"></audio>',
            e(route('filament.admin.media.asset', ['asset' => $asset->getKey()])),
        );
    }

    public static function scriptTitle(Video $video): ?string
    {
        return $video->scriptRevision?->script?->title;
    }
}
