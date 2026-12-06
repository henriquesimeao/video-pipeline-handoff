<?php

declare(strict_types=1);

use App\Domain\Characters\CharacterBible;
use App\Domain\Characters\CharacterFolderFile;
use App\Enums\CharacterImageRole;
use Tests\Support\CharacterFixtures;

describe('file names', function (): void {
    it('classifies the Cogwick names', function (string $name, ?CharacterImageRole $role, bool $approved, ?string $label): void {
        $file = CharacterFolderFile::classify($name);

        expect($file->role)->toBe($role)
            ->and($file->approvedByName)->toBe($approved)
            ->and($file->label)->toBe($label)
            ->and($file->isBible)->toBeFalse()
            ->and($file->skipReason)->toBeNull();
    })->with([
        ['cogwick-folha-APROVADA.png', CharacterImageRole::Sheet, true, 'folha aprovada'],
        ['cogwick-folha-1.png', CharacterImageRole::Sheet, false, 'folha 1'],
        ['cogwick-folha-2.png', CharacterImageRole::Sheet, false, 'folha 2'],
        ['cogwick-oficina-APROVADA.png', CharacterImageRole::Set, true, 'oficina aprovada'],
        ['cogwick-oficina-2.png', CharacterImageRole::Set, false, 'oficina 2'],
        ['cogwick-retrato-1x1.png', CharacterImageRole::PortraitSquare, false, 'retrato 1x1'],
        ['cogwick-retrato-16x9.jpg', CharacterImageRole::PortraitWide, false, 'retrato 16x9'],
        ['Max_Turnaround_Approved.webp', CharacterImageRole::Sheet, true, 'turnaround approved'],
        ['max-CENÁRIO-aprovado.JPEG', CharacterImageRole::Set, true, 'cenário aprovado'],
        ['max scenario 3.png', CharacterImageRole::Set, false, 'scenario 3'],
        ['max-sheet2.png', CharacterImageRole::Sheet, false, 'sheet2'],
        ['max-portrait-16x9-approved.png', CharacterImageRole::PortraitWide, true, 'portrait 16x9 approved'],
        // Role patterns match inside the normalised name, with or without separators (T17b L6).
        ['cogwick-retrato1x1.png', CharacterImageRole::PortraitSquare, false, 'retrato1x1'],
        ['cogwick-retrato-1x1.png', CharacterImageRole::PortraitSquare, false, 'retrato 1x1'],
        ['max_portrait_16x9.png', CharacterImageRole::PortraitWide, false, 'portrait 16x9'],
        ['cogwick-retrato16x9-APROVADO.jpg', CharacterImageRole::PortraitWide, true, 'retrato16x9 aprovado'],
        ['cogwick-folha2-aprovada.png', CharacterImageRole::Sheet, true, 'folha2 aprovada'],
        ['cogwick-folhaAPROVADA.png', CharacterImageRole::Sheet, true, 'folhaaprovada'],
        ['cogwick_set_2.png', CharacterImageRole::Set, false, 'set 2'],
        // Negated approvals are not approvals.
        ['cogwick-folha-nao-aprovada.png', CharacterImageRole::Sheet, false, 'folha nao aprovada'],
        ['cogwick-folha-não-aprovada.png', CharacterImageRole::Sheet, false, 'folha não aprovada'],
        ['cogwick-oficina-naoaprovada.png', CharacterImageRole::Set, false, 'oficina naoaprovada'],
        ['max-sheet-not-approved.png', CharacterImageRole::Sheet, false, 'sheet not approved'],
        ['max-sheet-not_approved.png', CharacterImageRole::Sheet, false, 'sheet not approved'],
        ['max-sheet-unapproved.png', CharacterImageRole::Sheet, false, 'sheet unapproved'],
    ]);

    it('recognises the bible', function (string $name): void {
        expect(CharacterFolderFile::classify($name)->isBible)->toBeTrue();
    })->with(['biblia-cogwick.md', 'Bíblia.md', 'bible_max.MD']);

    it('skips files it does not recognise, saying why', function (string $name, string $reason): void {
        $file = CharacterFolderFile::classify($name);

        expect($file->isImage())->toBeFalse()
            ->and($file->isBible)->toBeFalse()
            ->and($file->skipReason)->toContain($reason);
    })->with([
        ['notas.txt', 'não é uma imagem'],
        ['cogwick-folha.txt', 'não é uma imagem'],
        ['README.md', 'não é uma imagem'],
        ['cogwick-sunset.png', 'não indica o papel'],
        ['cogwick-settings.png', 'não indica o papel'],
        ['asset-1.png', 'não indica o papel'],
        ['cogwick-retrato.png', 'não indica o papel'],
        ['cogwick-folha-oficina.png', 'mais de um papel'],
        ['cogwick-retrato-1x1-16x9.png', 'mais de um papel'],
    ]);
});

describe('bible', function (): void {
    it('reads the expressions of two-column tables only', function (): void {
        $parsed = CharacterBible::expressions(CharacterFixtures::bible());

        expect($parsed['expressions'])->toBe([
            ['code' => 'E1', 'description' => 'Atento, olhando o objeto de perto, por cima dos óculos'],
            ['code' => 'E2', 'description' => 'Sobrancelha levantada, meio sorriso sob o bigode'],
            ['code' => 'G1', 'description' => 'Aponta com o indicador para uma peça'],
        ])->and($parsed['warnings'])->toBe([]);
    });

    it('keeps the first of a repeated code and skips empty or too long descriptions, with warnings', function (): void {
        $parsed = CharacterBible::expressions(implode("\n", [
            '| E1 | primeiro |',
            '| E1 | segundo |',
            '| E2 |  |',
            '| E3 | '.str_repeat('a', 301).' |',
            '| e4 | minúsculo não é código |',
        ]));

        expect($parsed['expressions'])->toBe([['code' => 'E1', 'description' => 'primeiro']])
            ->and($parsed['warnings'])->toBe([
                'Código E1 repetido na bíblia: vale a primeira linha.',
                'Código E2 ignorado: a descrição deve ter de 1 a 300 caracteres.',
                'Código E3 ignorado: a descrição deve ter de 1 a 300 caracteres.',
            ]);
    });

    it('warns when there are no expressions', function (): void {
        expect(CharacterBible::expressions("# Nada\n\ntexto")['warnings'])
            ->toBe(['Nenhuma expressão ou gesto encontrado na bíblia (linhas de tabela «| E1 | descrição |»).']);
    });

    it('reads the prompt suffix from the first code block under «Final padrão»', function (): void {
        expect(CharacterBible::promptSuffix(CharacterFixtures::bible()))
            ->toBe("Same character, same workshop and same props as the reference images.\nNo text, no logos.");
    });

    it('accepts an English «prompt suffix» heading and ignores headings inside code blocks', function (): void {
        $markdown = implode("\n", [
            '```',
            '## Final padrão (inside a code block)',
            '```',
            '## Prompt suffix',
            '~~~text',
            'Clean look.',
            '~~~',
        ]);

        expect(CharacterBible::promptSuffix($markdown))->toBe('Clean look.');
    });

    it('returns null when the heading has no code block before the next heading', function (): void {
        expect(CharacterBible::promptSuffix("## Final padrão\n\ntexto\n\n## Outro\n\n```\nnão é\n```"))->toBeNull()
            ->and(CharacterBible::promptSuffix('# Sem final'))->toBeNull();
    });
});
