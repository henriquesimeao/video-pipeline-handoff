<?php

declare(strict_types=1);

namespace App\Domain\Seo;

/**
 * Codes stored in `videos.seo.warnings` (a list, recomputed on every build or edit) and their pt_BR texts for the
 * panel. Warnings never block the `seo` step; the upload step (Phase 5) decides what to refuse (decision 83: the
 * description is never truncated).
 */
final class SeoWarning
{
    /** The owner changed the chapters block, so it could not be refreshed with the new audio. */
    public const string CHAPTERS_OUT_OF_DATE = 'chapters_out_of_date';

    /** The description already has its own chapter list, so ours was not added. */
    public const string DESCRIPTION_HAS_CHAPTERS = 'description_has_chapters';

    public const string DESCRIPTION_TOO_LONG = 'description_too_long';

    public const string TITLE_TOO_LONG = 'title_too_long';

    public const string TAGS_TOO_LONG = 'tags_too_long';

    public const string TITLE_ANGLE_BRACKETS = 'title_angle_brackets';

    public const string DESCRIPTION_ANGLE_BRACKETS = 'description_angle_brackets';

    /** @var array<string, string> */
    private const array MESSAGES = [
        self::CHAPTERS_OUT_OF_DATE => 'Os capítulos da descrição foram alterados à mão e não foram atualizados com o áudio novo: confira os tempos.',
        self::DESCRIPTION_HAS_CHAPTERS => 'A descrição já tem uma lista de capítulos; os capítulos gerados do áudio não foram adicionados.',
        self::DESCRIPTION_TOO_LONG => 'A descrição passa de '.SeoLimits::MAX_DESCRIPTION_BYTES.' bytes, o limite do YouTube: o upload será recusado até encurtá-la.',
        self::TITLE_TOO_LONG => 'O título passa de '.SeoLimits::MAX_TITLE_CHARACTERS.' caracteres, o limite do YouTube.',
        self::TAGS_TOO_LONG => 'As tags somam mais de '.SeoLimits::MAX_TAGS_CHARACTERS.' caracteres na contagem do YouTube (vírgulas e aspas das tags com espaço incluídas).',
        self::TITLE_ANGLE_BRACKETS => 'O título tem «<» ou «>», que o YouTube não aceita.',
        self::DESCRIPTION_ANGLE_BRACKETS => 'A descrição tem «<» ou «>», que o YouTube não aceita.',
    ];

    /**
     * pt_BR text of a warning code (the code itself when unknown).
     */
    public static function message(string $code): string
    {
        return self::MESSAGES[$code] ?? $code;
    }
}
