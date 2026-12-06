<?php

declare(strict_types=1);

namespace App\Domain\Characters;

use App\Enums\CharacterImageRole;
use Illuminate\Support\Str;

/**
 * What a file of a character folder is, from its name only (decision 100, pattern of `docs/personagem/`).
 * The rules run on the normalised name: lower case, accents removed (`CENÁRIO` → `cenario`), extension dropped.
 * Role patterns match anywhere in that name, so separators are optional (`retrato1x1`, `retrato-1x1`,
 * `portrait_16x9`, `folha2` all work):
 *
 * - Image (`.png`, `.jpg`, `.jpeg`, `.webp`): `folha|sheet|turnaround` → sheet; `oficina|cenario|scenario|set` → set;
 *   `retrato|portrait` followed somewhere by `1x1` → square portrait, by `16x9` → wide portrait. `set` is the only
 *   short word: it must not touch other letters (`set`, `set2`, `cogwick_set` match; `sunset`, `asset`, `settings`
 *   do not). A name matching two roles is not recognised.
 * - `aprovad` or `approved` anywhere marks the image approved, except when negated: `nao-aprovad`, `não-aprovad`,
 *   `not-approved`, `unapproved` (any or no separator between the two parts) are not approved.
 * - `biblia*.md` / `bible*.md` → the bible.
 * - The label is the name from the word holding the role on, in lower case: `cogwick-folha-2` → «folha 2».
 */
final class CharacterFolderFile
{
    /** @var array<string, string> role value => pattern on the normalised name */
    private const array ROLE_PATTERNS = [
        'sheet' => '/folha|sheet|turnaround/',
        'set' => '/oficina|cenario|scenario|(?<![a-z])set(?![a-z])/',
        'portrait_square' => '/(retrato|portrait).*1x1/',
        'portrait_wide' => '/(retrato|portrait).*16x9/',
    ];

    /** @var array<string, string> role value => pattern of the word the label starts at */
    private const array LABEL_ANCHORS = [
        'sheet' => '/folha|sheet|turnaround/',
        'set' => '/oficina|cenario|scenario|(?<![a-z])set(?![a-z])/',
        'portrait_square' => '/retrato|portrait/',
        'portrait_wide' => '/retrato|portrait/',
    ];

    private const string APPROVED = '/aprovad|approved/';

    private const string NOT_APPROVED = '/(nao|not|un)[-_.\s]*(aprovad|approved)/';

    private const array IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp'];

    private function __construct(
        public readonly string $name,
        public readonly ?CharacterImageRole $role,
        public readonly bool $approvedByName,
        public readonly ?string $label,
        public readonly bool $isBible,
        /** Why the file is skipped (null when recognised). */
        public readonly ?string $skipReason,
    ) {}

    public static function classify(string $filename): self
    {
        $extension = Str::lower(pathinfo($filename, PATHINFO_EXTENSION));
        $base = pathinfo($filename, PATHINFO_FILENAME);
        $normalizedName = self::normalize($base);

        if ($extension === 'md' && preg_match('/^(biblia|bible)/', $normalizedName) === 1) {
            return new self($filename, null, false, null, true, null);
        }

        if (! in_array($extension, self::IMAGE_EXTENSIONS, true)) {
            return self::skipped($filename, 'não é uma imagem (.png, .jpg, .webp) nem a bíblia (biblia*.md)');
        }

        $roles = array_keys(array_filter(
            self::ROLE_PATTERNS,
            fn (string $pattern): bool => preg_match($pattern, $normalizedName) === 1,
        ));

        if ($roles === []) {
            return self::skipped($filename, 'o nome não indica o papel (folha, oficina/cenário, retrato 1x1 ou 16x9)');
        }

        if (count($roles) > 1) {
            return self::skipped($filename, 'o nome indica mais de um papel');
        }

        $role = CharacterImageRole::from($roles[0]);
        $withoutNegations = (string) preg_replace(self::NOT_APPROVED, ' ', $normalizedName);
        $approved = preg_match(self::APPROVED, $withoutNegations) === 1;

        return new self($filename, $role, $approved, self::label($base, $role), false, null);
    }

    public function isImage(): bool
    {
        return $this->role !== null;
    }

    private static function normalize(string $text): string
    {
        return Str::lower(Str::ascii($text));
    }

    /**
     * The words of the name from the first one holding the role, lower case, joined by spaces.
     */
    private static function label(string $base, CharacterImageRole $role): string
    {
        $words = array_values(array_filter(preg_split('/[-_.\s]+/u', $base) ?: [], fn (string $word): bool => $word !== ''));
        $anchor = self::LABEL_ANCHORS[$role->value];
        $start = array_find_key($words, fn (string $word): bool => preg_match($anchor, self::normalize($word)) === 1) ?? 0;

        return Str::lower(implode(' ', array_slice($words, (int) $start)));
    }

    private static function skipped(string $filename, string $reason): self
    {
        return new self($filename, null, false, null, false, $reason);
    }
}
