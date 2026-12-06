<?php

declare(strict_types=1);

namespace App\Domain\Characters;

use App\Models\Character;
use Illuminate\Support\Str;

/**
 * Reads the structured parts of a character bible in markdown (decision 100, pattern of `docs/personagem/`).
 *
 * - Expressions and gestures: rows of a two-column markdown table whose first cell is a code (`| E1 | Atento… |`,
 *   `| G1 | Aponta… |`). Tables with other column counts (e.g. a clip list `| C01 | 22,0 s | … |`) are ignored.
 * - Prompt suffix: the first fenced code block under a heading that contains «Final padrão» or «prompt suffix»
 *   (case and accents ignored), before the next heading of the same or a higher level.
 */
final class CharacterBible
{
    /**
     * @return array{expressions: list<array{code: string, description: string}>, warnings: list<string>}
     */
    public static function expressions(string $markdown): array
    {
        $expressions = [];
        $warnings = [];
        $seen = [];

        foreach (self::lines($markdown) as $line) {
            $cells = self::tableCells($line);

            if ($cells === null || count($cells) !== 2 || preg_match(Character::EXPRESSION_CODE_PATTERN, $cells[0]) !== 1) {
                continue;
            }

            [$code, $description] = $cells;

            if (isset($seen[$code])) {
                $warnings[] = sprintf('Código %s repetido na bíblia: vale a primeira linha.', $code);

                continue;
            }

            if ($description === '' || mb_strlen($description) > Character::EXPRESSION_DESCRIPTION_MAX) {
                $warnings[] = sprintf(
                    'Código %s ignorado: a descrição deve ter de 1 a %d caracteres.',
                    $code,
                    Character::EXPRESSION_DESCRIPTION_MAX,
                );

                continue;
            }

            $seen[$code] = true;
            $expressions[] = ['code' => $code, 'description' => $description];
        }

        if ($expressions === []) {
            $warnings[] = 'Nenhuma expressão ou gesto encontrado na bíblia (linhas de tabela «| E1 | descrição |»).';
        }

        return ['expressions' => $expressions, 'warnings' => $warnings];
    }

    public static function promptSuffix(string $markdown): ?string
    {
        $headingLevel = null;
        $fence = null;
        $block = [];

        foreach (self::lines($markdown) as $line) {
            if ($fence !== null) {
                if (preg_match('/^\s{0,3}'.preg_quote($fence[0], '/').'{'.strlen($fence).',}\s*$/', $line) === 1) {
                    if ($headingLevel !== null) {
                        $suffix = trim(implode("\n", $block));

                        return $suffix === '' ? null : $suffix;
                    }

                    $fence = null;

                    continue;
                }

                $block[] = $line;

                continue;
            }

            if (preg_match('/^\s{0,3}(`{3,}|~{3,})/', $line, $match) === 1) {
                $fence = $match[1];
                $block = [];

                continue;
            }

            if (preg_match('/^\s{0,3}(#{1,6})\s+(.*)$/', $line, $match) === 1) {
                $level = strlen($match[1]);

                if ($headingLevel !== null && $level <= $headingLevel) {
                    $headingLevel = null;
                }

                if ($headingLevel === null && self::isSuffixHeading($match[2])) {
                    $headingLevel = $level;
                }
            }
        }

        return null;
    }

    private static function isSuffixHeading(string $heading): bool
    {
        $normalized = Str::lower(Str::ascii($heading));

        return str_contains($normalized, 'final padrao') || str_contains($normalized, 'prompt suffix');
    }

    /**
     * Trimmed cells of a markdown table row, or null when the line is not a row.
     *
     * @return list<string>|null
     */
    private static function tableCells(string $line): ?array
    {
        $line = trim($line);

        if (! str_starts_with($line, '|') || ! str_ends_with($line, '|') || strlen($line) < 3) {
            return null;
        }

        return array_map(trim(...), explode('|', substr($line, 1, -1)));
    }

    /**
     * @return list<string>
     */
    private static function lines(string $markdown): array
    {
        return preg_split('/\r\n|\r|\n/', $markdown) ?: [];
    }
}
