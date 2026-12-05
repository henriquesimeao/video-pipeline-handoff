<?php

declare(strict_types=1);

namespace App\Filament\Resources\Scripts\Support;

use App\Models\ScriptRevision;
use Illuminate\Support\Str;
use JsonException;

/**
 * "Baixar JSON": the revision payload as a pretty-printed file.
 *
 * Built from the raw JSON column decoded as objects, so `{}` stays `{}` (the `array` cast would turn it into `[]`).
 * MySQL reorders object keys, so the file is not byte-equal to the imported one, but its canonical checksum is.
 */
final class RevisionDownload
{
    private const int FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /**
     * `<slug-do-título>.r<revision>.json`, from the title of this revision.
     */
    public static function filename(ScriptRevision $revision): string
    {
        $title = data_get(RevisionAttributes::payload($revision), 'title');
        $slug = Str::slug(is_string($title) && $title !== '' ? $title : (string) $revision->script?->title);

        return sprintf('%s.r%d.json', $slug !== '' ? $slug : 'roteiro', $revision->revision);
    }

    /**
     * @throws JsonException when the stored payload is not valid JSON
     */
    public static function contents(ScriptRevision $revision): string
    {
        $raw = $revision->getRawOriginal('payload');

        return json_encode(json_decode(is_string($raw) ? $raw : 'null', false, 512, JSON_THROW_ON_ERROR), self::FLAGS)."\n";
    }
}
