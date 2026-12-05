<?php

declare(strict_types=1);

namespace App\Domain\Audio;

/**
 * The script's `delivery` as an ElevenLabs audio tag (decision 52).
 *
 * With a model that supports audio tags, the narration is sent prefixed with `[<delivery>] `; otherwise the
 * narration goes as is and `delivery` is ignored. Captions and duration estimates always use the plain narration.
 * There is deliberately no "strip tags" helper: a narration may contain legitimate brackets (`in [1854]`), so the
 * prefix is removed by its length (`TtsRequest::$tagPrefixLength`, `tag_prefix_length` in the alignment file).
 */
final class DeliveryTags
{
    public const int MAX_TAG_LENGTH = 200;

    /**
     * Square-bracket-like characters removed from the tag (ASCII and full-width/CJK/math variants), so the tag
     * can never close early or open a second one.
     */
    private const string BRACKETS = '\[\]［］【】〔〕〖〗〘〙〚〛⟦⟧⁅⁆﹝﹞';

    /**
     * Narration as sent to the model: `prefix() . $narration`.
     */
    public static function apply(string $narration, ?string $delivery, bool $modelSupportsTags): string
    {
        return self::prefix($delivery, $modelSupportsTags).$narration;
    }

    /**
     * `"[<tag>] "`, or `''` when the model has no audio tags or the cleaned delivery is empty.
     */
    public static function prefix(?string $delivery, bool $modelSupportsTags): string
    {
        if (! $modelSupportsTags || $delivery === null) {
            return '';
        }

        $tag = self::clean($delivery);

        return $tag === '' ? '' : "[{$tag}] ";
    }

    /**
     * Tag content: no brackets, no control or format characters (zero-width, bidi marks, BOM), single spaces,
     * at most 200 characters.
     */
    private static function clean(string $delivery): string
    {
        $tag = (string) preg_replace('/\p{Cf}/u', '', $delivery);
        $tag = (string) preg_replace('/['.self::BRACKETS.'\p{Cc}]/u', ' ', $tag);
        $tag = trim((string) preg_replace('/\s+/u', ' ', $tag));

        return trim(mb_substr($tag, 0, self::MAX_TAG_LENGTH));
    }
}
