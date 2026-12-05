<?php

declare(strict_types=1);

namespace App\Domain\Seo;

use App\Models\Video;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * `videos.seo` (decision 81): `{title, description, tags}` as built by {@see SeoBuilder}, plus `edited_at` (ISO 8601,
 * UTC) once the owner edited it in the panel.
 *
 * {@see refresh()} is idempotent and never overwrites an owner's edit: when `edited_at` is present, title, tags and
 * the rest of the description stay as the owner left them and only the chapters block inside the description is
 * refreshed ({@see SeoBuilder::replaceChapters()}).
 */
final readonly class VideoSeo
{
    public const string EDITED_AT = 'edited_at';

    public function __construct(private SeoBuilder $builder) {}

    /**
     * Builds (or refreshes the chapters of) the video's SEO and stores it.
     *
     * @return array<string, mixed> the stored `videos.seo`
     *
     * @throws SeoUnavailable when a scene has no audio yet (nothing is stored)
     */
    public function refresh(Video $video): array
    {
        $chapters = $this->builder->chapters($video);
        $fresh = $this->builder->forVideo($video, $chapters);

        return DB::transaction(function () use ($video, $fresh, $chapters): array {
            $locked = Video::query()->whereKey($video->getKey())->lockForUpdate()->firstOrFail();
            $current = $locked->getAttribute('seo');

            if (is_array($current) && self::isEdited($current)) {
                $description = is_string($current['description'] ?? null) ? $current['description'] : '';
                $seo = [...$current, 'description' => SeoBuilder::replaceChapters($description, $chapters)];
            } else {
                $seo = $fresh;
            }

            // Loose comparison: MySQL JSON columns do not keep the key order.
            if ($seo != $current) {
                $locked->forceFill(['seo' => $seo])->save();
            }

            $video->setRawAttributes($locked->getAttributes(), true);

            return $seo;
        });
    }

    /**
     * The owner's edit from the panel: stored with `edited_at` = now, so later refreshes only touch the chapters.
     *
     * @param  list<string>  $tags
     * @return array<string, mixed> the stored `videos.seo`
     *
     * @throws InvalidArgumentException when the title is empty
     */
    public function edit(Video $video, string $title, string $description, array $tags): array
    {
        if (trim($title) === '') {
            throw new InvalidArgumentException('The SEO title must not be empty.');
        }

        $seo = [
            'title' => $title,
            'description' => $description,
            'tags' => $tags,
            self::EDITED_AT => CarbonImmutable::now('UTC')->toIso8601String(),
        ];

        $video->forceFill(['seo' => $seo])->save();

        return $seo;
    }

    /**
     * @param  array<array-key, mixed>  $seo
     */
    public static function isEdited(array $seo): bool
    {
        return is_string($seo[self::EDITED_AT] ?? null) && $seo[self::EDITED_AT] !== '';
    }
}
