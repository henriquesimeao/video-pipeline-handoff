<?php

declare(strict_types=1);

namespace App\Filament\Resources\Videos\Support;

use App\Domain\Costs\CostMath;
use App\Domain\Costs\UsdFormat;
use App\Domain\Seo\SeoLimits;
use App\Enums\AssetType;
use App\Http\Controllers\AssetMediaController;
use App\Models\Asset;
use App\Models\Video;

/**
 * Display helpers of the video pages: durations, cost sums, the `<audio>` player and the image preview.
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
     * Player for an audio or music asset streamed through the authenticated media route (never a disk path).
     */
    public static function player(?Asset $asset): ?string
    {
        if ($asset === null || ! in_array($asset->type, [AssetType::Audio, AssetType::Music], true)) {
            return null;
        }

        return sprintf(
            '<audio controls preload="none" style="max-width: 18rem; height: 2rem" src="%s"></audio>',
            e(AssetMediaController::url($asset)),
        );
    }

    /**
     * Preview of a scene image or thumbnail asset through the authenticated media route (never a disk path), linking
     * to the full image in a new tab.
     */
    public static function image(?Asset $asset): ?string
    {
        if ($asset === null || ! in_array($asset->type, [AssetType::Visual, AssetType::Thumbnail], true) || ! AssetMediaController::serves($asset)) {
            return null;
        }

        $url = e(AssetMediaController::url($asset));

        // A character scene's bank clip (decision 104): a muted player instead of an image.
        if (AssetMediaController::isClip($asset)) {
            return sprintf(
                '<video controls muted preload="none" style="max-width: 10rem; max-height: 6rem; border-radius: 0.25rem" src="%s" title="%s"></video>',
                $url,
                e('Clipe da cena '.($asset->scene_key ?? '')),
            );
        }

        return sprintf(
            '<a href="%s" target="_blank" rel="noopener noreferrer"><img src="%s" alt="%s" loading="lazy" '
            .'style="max-width: 10rem; max-height: 6rem; border-radius: 0.25rem"></a>',
            $url,
            $url,
            e($asset->type === AssetType::Thumbnail ? 'Arte da thumbnail' : 'Imagem da cena '.($asset->scene_key ?? '')),
        );
    }

    public static function scriptTitle(Video $video): ?string
    {
        return $video->scriptRevision?->script?->title;
    }

    /**
     * SEO counters as YouTube counts them ({@see SeoLimits}): title in characters.
     */
    public static function titleCounter(string $title): string
    {
        return sprintf('%s / %s caracteres', UsdFormat::credits(mb_strlen($title)), UsdFormat::credits(SeoLimits::MAX_TITLE_CHARACTERS));
    }

    /**
     * Description in UTF-8 bytes (an accented letter counts 2).
     */
    public static function descriptionCounter(string $description): string
    {
        return sprintf('%s / %s bytes (UTF-8)', UsdFormat::credits(strlen($description)), UsdFormat::credits(SeoLimits::MAX_DESCRIPTION_BYTES));
    }

    /**
     * Tags in YouTube's count: + 2 per tag with a space (quotes) and + 1 per comma between tags.
     *
     * @param  list<string>  $tags
     */
    public static function tagsCounter(array $tags): string
    {
        return sprintf(
            '%s / %s caracteres (contagem do YouTube: aspas nas tags com espaço e vírgulas)',
            UsdFormat::credits(SeoLimits::tagsLength($tags)),
            UsdFormat::credits(SeoLimits::MAX_TAGS_CHARACTERS),
        );
    }
}
