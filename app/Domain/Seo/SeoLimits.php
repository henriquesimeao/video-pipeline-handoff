<?php

declare(strict_types=1);

namespace App\Domain\Seo;

/**
 * YouTube limits on a video's metadata, checked without changing anything (decision 83: never truncate):
 *
 * - description: at most 5 000 bytes in UTF-8 (an accented letter counts 2);
 * - title: at most 100 characters;
 * - tags: at most 500 characters in total, counted as YouTube does: each tag's characters, + 2 for the quotes
 *   YouTube adds around a tag that contains a space, + 1 for each comma between tags;
 * - no `<` or `>` in the title or the description.
 */
final class SeoLimits
{
    public const int MAX_DESCRIPTION_BYTES = 5_000;

    public const int MAX_TITLE_CHARACTERS = 100;

    public const int MAX_TAGS_CHARACTERS = 500;

    /**
     * Warning codes ({@see SeoWarning}) of the limits that are exceeded, in a fixed order.
     *
     * @param  list<string>  $tags
     * @return list<string>
     */
    public static function warnings(string $title, string $description, array $tags): array
    {
        $warnings = [];

        if (mb_strlen($title) > self::MAX_TITLE_CHARACTERS) {
            $warnings[] = SeoWarning::TITLE_TOO_LONG;
        }

        if (strlen($description) > self::MAX_DESCRIPTION_BYTES) {
            $warnings[] = SeoWarning::DESCRIPTION_TOO_LONG;
        }

        if (self::tagsLength($tags) > self::MAX_TAGS_CHARACTERS) {
            $warnings[] = SeoWarning::TAGS_TOO_LONG;
        }

        if (strpbrk($title, '<>') !== false) {
            $warnings[] = SeoWarning::TITLE_ANGLE_BRACKETS;
        }

        if (strpbrk($description, '<>') !== false) {
            $warnings[] = SeoWarning::DESCRIPTION_ANGLE_BRACKETS;
        }

        return $warnings;
    }

    /**
     * Length of the tags as YouTube counts it (see the class docblock).
     *
     * @param  list<string>  $tags
     */
    public static function tagsLength(array $tags): int
    {
        $length = max(0, count($tags) - 1);

        foreach ($tags as $tag) {
            $length += mb_strlen($tag) + (preg_match('/\s/u', $tag) === 1 ? 2 : 0);
        }

        return $length;
    }
}
