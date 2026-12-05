<?php

declare(strict_types=1);

namespace App\Domain\Seo;

use App\Models\Video;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * `videos.seo` (decision 81):
 *
 * - `title`, `description`, `tags`: as built by {@see SeoBuilder}, or as the owner edited them;
 * - `chapters_block`: the chapters block last put into the description by the system (`''` when none), so a refresh
 *   can find and replace exactly that text;
 * - `warnings`: list of {@see SeoWarning} codes, recomputed on every refresh and edit;
 * - `edited_at` (ISO 8601, UTC): present once the owner edited it in the panel.
 *
 * {@see refresh()} is idempotent and never changes owner text. Without `edited_at` the whole SEO is rebuilt from the
 * script. With `edited_at`, title and tags stay as the owner left them and in the description only an exact,
 * single occurrence of `chapters_block` is replaced (or removed when the new audio gives fewer than 3 chapters).
 * When the stored block is not found verbatim, the description is left alone and `chapters_out_of_date` is set.
 * A description that already has its own chapter list never gets ours (`description_has_chapters`).
 */
final readonly class VideoSeo
{
    public const string EDITED_AT = 'edited_at';

    public const string CHAPTERS_BLOCK = 'chapters_block';

    public const string WARNINGS = 'warnings';

    public function __construct(private SeoBuilder $builder) {}

    /**
     * Builds (or refreshes the chapters of) the video's SEO and stores it.
     *
     * @return array<string, mixed> the stored `videos.seo`
     *
     * @throws SeoUnavailable when the audio is not complete yet (nothing is stored)
     */
    public function refresh(Video $video): array
    {
        $block = ChapterBuilder::block($this->builder->chapters($video));
        $base = $this->builder->payloadSeo($video);

        return DB::transaction(function () use ($video, $block, $base): array {
            $locked = Video::query()->whereKey($video->getKey())->lockForUpdate()->firstOrFail();
            $current = $locked->getAttribute('seo');

            $seo = is_array($current) && self::isEdited($current)
                ? self::refreshEdited($current, $block)
                : self::fresh($base, $block);

            // Loose comparison: MySQL JSON columns do not keep the key order.
            if ($seo != $current) {
                $locked->forceFill(['seo' => $seo])->save();
            }

            $video->setRawAttributes($locked->getAttributes(), true);

            return $seo;
        });
    }

    /**
     * The owner's edit from the panel: stored with `edited_at` = now, so later refreshes only touch the chapters
     * block. The stored `chapters_block` is kept; when the edit no longer contains it verbatim,
     * `chapters_out_of_date` is set.
     *
     * `$expectedChaptersHash` ({@see chaptersHash()} of the SEO the form was filled from): when given and the stored
     * chapters block changed since (a {@see refresh()} with new audio ran while the form was open), nothing is saved,
     * so the owner never overwrites chapters they did not see (T14d L5).
     *
     * @param  list<string>  $tags
     * @return array<string, mixed> the stored `videos.seo`
     *
     * @throws InvalidArgumentException when the title is empty
     * @throws SeoEditConflict when the chapters block changed since the form was filled
     */
    public function edit(Video $video, string $title, string $description, array $tags, ?string $expectedChaptersHash = null): array
    {
        if (trim($title) === '') {
            throw new InvalidArgumentException('The SEO title must not be empty.');
        }

        return DB::transaction(function () use ($video, $title, $description, $tags, $expectedChaptersHash): array {
            $locked = Video::query()->whereKey($video->getKey())->lockForUpdate()->firstOrFail();
            $current = $locked->getAttribute('seo');
            $block = is_array($current) ? self::string($current[self::CHAPTERS_BLOCK] ?? null) : '';

            if ($expectedChaptersHash !== null && ! hash_equals(self::hashOf($block), $expectedChaptersHash)) {
                throw new SeoEditConflict;
            }

            $chapterWarnings = $block !== '' && SeoDescription::occurrences($description, $block) !== 1
                ? [SeoWarning::CHAPTERS_OUT_OF_DATE]
                : [];

            $seo = self::withWarnings([
                'title' => $title,
                'description' => $description,
                'tags' => $tags,
                self::CHAPTERS_BLOCK => $block,
                self::EDITED_AT => CarbonImmutable::now('UTC')->toIso8601String(),
            ], $chapterWarnings);

            $locked->forceFill(['seo' => $seo])->save();
            $video->setRawAttributes($locked->getAttributes(), true);

            return $seo;
        });
    }

    /**
     * @param  array<array-key, mixed>  $seo
     */
    public static function isEdited(array $seo): bool
    {
        return is_string($seo[self::EDITED_AT] ?? null) && $seo[self::EDITED_AT] !== '';
    }

    /**
     * Fingerprint of the stored chapters block (sha256 of `chapters_block`, `''` when none), sent with the «Editar
     * SEO» form and checked by {@see edit()}.
     */
    public static function chaptersHash(mixed $seo): string
    {
        return self::hashOf(is_array($seo) ? self::string($seo[self::CHAPTERS_BLOCK] ?? null) : '');
    }

    private static function hashOf(string $block): string
    {
        return hash('sha256', $block);
    }

    /**
     * SEO rebuilt from the script, with the chapters appended unless the description has its own list.
     *
     * @param  array{title: string, description: string, tags: list<string>}  $base
     * @return array<string, mixed>
     */
    private static function fresh(array $base, string $block): array
    {
        $warnings = [];
        $stored = '';

        if ($block !== '') {
            if (SeoDescription::hasChapterList($base['description'])) {
                $warnings[] = SeoWarning::DESCRIPTION_HAS_CHAPTERS;
            } else {
                $base['description'] = SeoDescription::append($base['description'], $block);
                $stored = $block;
            }
        }

        return self::withWarnings([...$base, self::CHAPTERS_BLOCK => $stored], $warnings);
    }

    /**
     * The owner's SEO with only the system's chapters block refreshed (see the class docblock).
     *
     * @param  array<array-key, mixed>  $current
     * @return array<string, mixed>
     */
    private static function refreshEdited(array $current, string $block): array
    {
        $description = self::string($current['description'] ?? null);
        $old = self::string($current[self::CHAPTERS_BLOCK] ?? null);
        $warnings = [];
        $stored = '';

        if ($old !== '') {
            $replaced = SeoDescription::replaceBlock($description, $old, $block);

            if ($replaced === null) {
                $warnings[] = SeoWarning::CHAPTERS_OUT_OF_DATE;
                $stored = $old;
            } else {
                $description = $replaced;
                $stored = $block;
            }
        } elseif ($block !== '') {
            if (SeoDescription::hasChapterList($description)) {
                $warnings[] = SeoWarning::DESCRIPTION_HAS_CHAPTERS;
            } else {
                $description = SeoDescription::append($description, $block);
                $stored = $block;
            }
        }

        /** @var array<string, mixed> $current */
        return self::withWarnings([...$current, 'description' => $description, self::CHAPTERS_BLOCK => $stored], $warnings);
    }

    /**
     * `$seo` with `warnings` = the chapter warnings followed by the YouTube limit warnings ({@see SeoLimits}).
     *
     * @param  array<string, mixed>  $seo
     * @param  list<string>  $chapterWarnings
     * @return array<string, mixed>
     */
    private static function withWarnings(array $seo, array $chapterWarnings): array
    {
        $tags = is_array($seo['tags'] ?? null) ? array_values(array_filter($seo['tags'], is_string(...))) : [];
        $limits = SeoLimits::warnings(self::string($seo['title'] ?? null), self::string($seo['description'] ?? null), $tags);

        $seo[self::WARNINGS] = array_values(array_unique([...$chapterWarnings, ...$limits]));

        return $seo;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
