<?php

declare(strict_types=1);

namespace App\Domain\Audio;

/**
 * The script's `delivery` as an ElevenLabs audio tag (decision 52).
 *
 * With a model that supports audio tags, `apply()` prefixes the narration with `[<delivery>] `; otherwise the
 * narration goes as is and `delivery` is ignored. Captions and duration estimates always use the plain narration:
 * `strip()` removes any `[...]` tag from a text.
 */
final class DeliveryTags
{
    public const int MAX_TAG_LENGTH = 200;

    public static function apply(string $narration, ?string $delivery, bool $modelSupportsTags): string
    {
        if (! $modelSupportsTags || $delivery === null) {
            return $narration;
        }

        $tag = self::clean($delivery);

        return $tag === '' ? $narration : "[{$tag}] {$narration}";
    }

    /**
     * Text without `[...]` tags. Spaces around a removed tag collapse to one; a tag right before punctuation
     * takes its leading spaces with it ("Hello [laughs]." → "Hello."); the result is trimmed.
     */
    public static function strip(string $text): string
    {
        $tags = '(?:[ \t]*\[[^\[\]]*\])+[ \t]*';

        $text = (string) preg_replace("/{$tags}(?=[,.;:!?…])/u", '', $text);
        $text = (string) preg_replace("/{$tags}/u", ' ', $text);

        return trim($text);
    }

    /**
     * Tag content: no brackets, no control characters, single spaces, at most 200 characters.
     */
    private static function clean(string $delivery): string
    {
        $tag = (string) preg_replace('/[\[\]\p{Cc}]/u', ' ', $delivery);
        $tag = trim((string) preg_replace('/\s+/u', ' ', $tag));

        return trim(mb_substr($tag, 0, self::MAX_TAG_LENGTH));
    }
}
