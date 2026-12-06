<?php

declare(strict_types=1);

use App\Console\Commands\CharacterImportCommand;
use App\Domain\Characters\CharacterFolderImport;
use App\Domain\Characters\CharacterImageException;
use App\Domain\Characters\CharacterImages;
use App\Enums\CharacterImageRole;
use App\Enums\CharacterKind;
use App\Models\Character;
use App\Models\CharacterImage;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CharacterFixtures;

beforeEach(function (): void {
    Storage::fake('local');
});

afterEach(function (): void {
    CharacterFixtures::removeFolders();
});

/**
 * @param  array<string, string|null>  $override
 */
function cogwickFolder(array $override = []): string
{
    return CharacterFixtures::cogwickFolder($override);
}

function importedCharacter(string $name = 'Professor Cogwick'): Character
{
    return Character::query()->where('name', $name)->sole();
}

/**
 * @return array<string, array{label: ?string, approved: bool}>
 */
function imagesByLabel(Character $character): array
{
    return $character->images()->orderBy('label')->get()
        ->mapWithKeys(fn (CharacterImage $image): array => [
            (string) $image->label => ['role' => $image->role, 'approved' => $image->approved],
        ])
        ->all();
}

describe('new character from a Cogwick-like folder', function (): void {
    it('imports roles, approvals, deduplicated images, labels, bible, expressions and prompt suffix', function (): void {
        $folder = cogwickFolder();
        $size = fn (string $file, string $dimensions): string => sprintf(
            '%s, %s KB',
            $dimensions,
            number_format((int) filesize("{$folder}/{$file}") / 1024, 0, ',', '.'),
        );

        $this->artisan('pipeline:character-import', ['folder' => $folder, '--name' => 'Professor Cogwick'])
            ->expectsTable(
                ['Papel', 'Arquivo', 'Tamanho', 'Aprovada', 'Duplicatas'],
                [
                    ['Folha de personagem', 'cogwick-folha-1.png', $size('cogwick-folha-1.png', '32×18'), 'sim', 'cogwick-folha-APROVADA.png'],
                    ['Folha de personagem', 'cogwick-folha-2.png', $size('cogwick-folha-2.png', '32×18'), 'não', '—'],
                    ['Cenário', 'cogwick-oficina-1.png', $size('cogwick-oficina-1.png', '32×18'), 'sim', 'cogwick-oficina-APROVADA.png'],
                    ['Cenário', 'cogwick-oficina-2.png', $size('cogwick-oficina-2.png', '32×18'), 'não', '—'],
                    ['Retrato 1:1', 'cogwick-retrato-1x1.png', $size('cogwick-retrato-1x1.png', '24×24'), 'sim', '—'],
                    ['Retrato 16:9', 'cogwick-retrato-16x9.jpg', $size('cogwick-retrato-16x9.jpg', '32×18'), 'sim', '—'],
                ],
            )
            ->expectsOutputToContain('Bíblia: biblia-cogwick.md · 3 expressões/gestos (E1, E2, G1)')
            ->expectsOutputToContain('Ignorado: notas.txt')
            ->expectsConfirmation(CharacterImportCommand::CONFIRMATION, 'yes')
            ->expectsOutputToContain('Personagem criado «Professor Cogwick»')
            ->assertSuccessful();

        $character = importedCharacter();

        expect($character->kind)->toBe(CharacterKind::Reference)
            ->and($character->isReady())->toBeTrue()
            ->and($character->bible)->toBe(CharacterFixtures::bible())
            ->and($character->expressionCodes())->toBe(['E1', 'E2', 'G1'])
            ->and($character->prompt_suffix)->toBe("Same character, same workshop and same props as the reference images.\nNo text, no logos.")
            ->and($character->sprite_disk)->toBeNull()
            ->and(imagesByLabel($character))->toBe([
                'folha 1' => ['role' => CharacterImageRole::Sheet, 'approved' => true],
                'folha 2' => ['role' => CharacterImageRole::Sheet, 'approved' => false],
                'oficina 1' => ['role' => CharacterImageRole::Set, 'approved' => true],
                'oficina 2' => ['role' => CharacterImageRole::Set, 'approved' => false],
                'retrato 16x9' => ['role' => CharacterImageRole::PortraitWide, 'approved' => true],
                'retrato 1x1' => ['role' => CharacterImageRole::PortraitSquare, 'approved' => true],
            ])
            ->and($character->approvedImage(CharacterImageRole::Sheet)?->sha256)
            ->toBe(hash_file('sha256', "{$folder}/cogwick-folha-APROVADA.png"));

        $files = Storage::disk('local')->allFiles();

        expect($files)->toHaveCount(6)
            ->and(collect($files)->every(fn (string $path): bool => str_starts_with($path, 'characters/'.$character->getKey().'/')))->toBeTrue()
            ->and(Storage::disk('local')->directories('characters'))->toBe(['characters/'.$character->getKey()]);
    });

    it('writes nothing when the confirmation is declined', function (): void {
        $this->artisan('pipeline:character-import', ['folder' => cogwickFolder(), '--name' => 'Professor Cogwick'])
            ->expectsConfirmation(CharacterImportCommand::CONFIRMATION, 'no')
            ->expectsOutput('Nada foi gravado.')
            ->assertSuccessful();

        expect(Character::query()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    });

    it('accepts a folder relative to the project root', function (): void {
        $relative = 'storage/framework/testing/character-fixture-'.Str::lower((string) Str::ulid());
        File::copyDirectory(cogwickFolder(), base_path($relative));

        try {
            $this->artisan('pipeline:character-import', ['folder' => $relative, '--name' => 'Cogwick', '--force' => true])
                ->assertSuccessful();
        } finally {
            File::deleteDirectory(base_path($relative));
        }

        expect(importedCharacter('Cogwick')->images()->count())->toBe(6);
    });

    it('approves nothing among several portraits of a role without «aprovad» in the name', function (): void {
        $this->artisan('pipeline:character-import', [
            'folder' => cogwickFolder(['cogwick-retrato-1x1-b.png' => CharacterFixtures::png(24, 24, 99)]),
            '--name' => 'Cogwick',
            '--force' => true,
        ])->assertSuccessful();

        expect(importedCharacter('Cogwick')->approvedImage(CharacterImageRole::PortraitSquare))->toBeNull();
    });

    it('imports with a warning when the bible has no expressions and no suffix', function (): void {
        $this->artisan('pipeline:character-import', [
            'folder' => cogwickFolder(['biblia-cogwick.md' => "# Bíblia\n\nSó texto."]),
            '--name' => 'Cogwick',
            '--force' => true,
        ])
            ->expectsOutputToContain('Aviso: Nenhuma expressão ou gesto encontrado na bíblia')
            ->expectsOutputToContain('Aviso: Nenhum bloco de código sob um título «Final padrão»')
            ->assertSuccessful();

        expect(importedCharacter('Cogwick')->expressions)->toBe([])
            ->and(importedCharacter('Cogwick')->prompt_suffix)->toBeNull();
    });
});

describe('errors (nothing written)', function (): void {
    it('refuses', function (array $arguments, string $message): void {
        Character::factory()->reference()->create(['name' => 'Taken']);

        $arguments = ['folder' => cogwickFolder(), '--force' => true, ...$arguments];

        $this->artisan('pipeline:character-import', $arguments)
            ->expectsOutputToContain($message)
            ->assertFailed();

        expect(Character::query()->count())->toBe(1)
            ->and(CharacterImage::query()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    })->with([
        'missing folder' => [['folder' => '/nowhere/at/all', '--name' => 'X'], 'Pasta não encontrada: /nowhere/at/all'],
        'name taken' => [['--name' => 'Taken'], 'Já existe um personagem «Taken»'],
        'no name nor character' => [[], 'Use --name=<nome> para criar um personagem ou --character=<id>'],
        'both name and character' => [['--name' => 'X', '--character' => 'y'], 'só um dos dois'],
        'unknown character' => [['--character' => '019af3c2-7b1c-7d2e-8f3a-000000000000'], 'Personagem não encontrado'],
    ]);

    it('refuses folder problems', function (array $override, string $message): void {
        $this->artisan('pipeline:character-import', ['folder' => cogwickFolder($override), '--name' => 'Cogwick', '--force' => true])
            ->expectsOutputToContain('Nada foi gravado:')
            ->expectsOutputToContain($message)
            ->assertFailed();

        expect(Character::query()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    })->with([
        'two approved sheets' => [
            ['cogwick-folha-2-aprovada.png' => CharacterFixtures::png(32, 18, 12)],
            'Mais de uma imagem aprovada para «Folha de personagem»: cogwick-folha-1.png, cogwick-folha-2-aprovada.png.',
        ],
        'no set' => [
            ['cogwick-oficina-APROVADA.png' => null, 'cogwick-oficina-1.png' => null, 'cogwick-oficina-2.png' => null],
            'Nenhuma imagem aprovada para «Cenário»',
        ],
        'no approved set' => [['cogwick-oficina-APROVADA.png' => null], 'Nenhuma imagem aprovada para «Cenário»'],
        'no bible' => [['biblia-cogwick.md' => null], 'Falta a bíblia do personagem'],
        'not an image' => [['cogwick-folha-3.png' => 'text'], 'cogwick-folha-3.png: Formato de imagem não aceito'],
        'same bytes, two roles' => [
            ['cogwick-retrato-16x9.png' => CharacterFixtures::png(32, 18, 10)],
            'Arquivos com o mesmo conteúdo e papéis diferentes',
        ],
    ]);

    it('rolls back and leaves no files when writing fails halfway', function (): void {
        $created = 0;
        CharacterImage::created(function () use (&$created): void {
            if (++$created === 3) {
                throw new RuntimeException('disk exploded');
            }
        });

        $this->artisan('pipeline:character-import', ['folder' => cogwickFolder(), '--name' => 'Cogwick', '--force' => true])
            ->expectsOutputToContain('A importação falhou e nada foi gravado: disk exploded')
            ->assertFailed();

        expect(Character::query()->count())->toBe(0)
            ->and(CharacterImage::query()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles())->toBe([])
            ->and(Storage::disk('local')->allDirectories())->toBe(['characters']);
    });

    it('refuses to run a plan with errors', function (): void {
        $import = app(CharacterFolderImport::class);
        $plan = $import->plan(cogwickFolder(['biblia-cogwick.md' => null]));

        expect(fn () => $import->run($plan, null, 'Cogwick'))->toThrow(RuntimeException::class);
    });

    it('refuses a bible over 512 KB', function (): void {
        $bible = CharacterFixtures::bible();
        $oversized = $bible.str_repeat(' ', Character::MAX_BIBLE_BYTES - strlen($bible) + 1);

        $this->artisan('pipeline:character-import', [
            'folder' => cogwickFolder(['biblia-cogwick.md' => $oversized]),
            '--name' => 'Cogwick',
            '--force' => true,
        ])
            ->expectsOutputToContain('biblia-cogwick.md: A bíblia tem 513 KB; o máximo é 512 KB.')
            ->assertFailed();

        expect(Character::query()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    });

    it('stores a bible of exactly 512 KB (mediumtext column)', function (): void {
        $bible = CharacterFixtures::bible();
        $largest = $bible.str_repeat('x', Character::MAX_BIBLE_BYTES - strlen($bible));

        $this->artisan('pipeline:character-import', [
            'folder' => cogwickFolder(['biblia-cogwick.md' => "\xEF\xBB\xBF".$largest]),
            '--name' => 'Cogwick',
            '--force' => true,
        ])->assertSuccessful();

        expect(strlen((string) importedCharacter('Cogwick')->bible))->toBe(Character::MAX_BIBLE_BYTES);
    });

    it('stops when a file changes, is replaced or disappears after the plan was shown', function (?string $bytes): void {
        $folder = cogwickFolder();
        $import = app(CharacterFolderImport::class);
        $plan = $import->plan($folder);

        if ($bytes === null) {
            unlink("{$folder}/cogwick-oficina-2.png");
        } else {
            file_put_contents("{$folder}/cogwick-oficina-2.png", $bytes);
        }

        expect(fn () => $import->run($plan, null, 'Cogwick'))
            ->toThrow(CharacterImageException::class, 'O arquivo cogwick-oficina-2.png mudou durante a importação; rode de novo.');

        expect(Character::query()->count())->toBe(0)
            ->and(CharacterImage::query()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles())->toBe([])
            ->and(Storage::disk('local')->allDirectories())->toBe(['characters']);
    })->with([
        'other image' => [CharacterFixtures::png(32, 18, 77)],
        'other size' => [CharacterFixtures::png(48, 18, 21)],
        'not an image' => ['text now'],
        'removed' => [null],
    ]);

    it('removes the written files when the commit fails', function (): void {
        // RefreshDatabase wraps the test in a transaction, so the import's transaction is a savepoint and its real
        // commit cannot be failed here; a listener on its «committed» event throws at the same point instead. MySQL
        // rolls the rows back on a real commit failure; this test pins the file cleanup and the error path.
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event): void {
            if ($event->connection->transactionLevel() === 1) {
                throw new RuntimeException('commit lost');
            }
        });

        $this->artisan('pipeline:character-import', ['folder' => cogwickFolder(), '--name' => 'Cogwick', '--force' => true])
            ->expectsOutputToContain('A importação falhou e nada foi gravado: commit lost')
            ->assertFailed();

        expect(Storage::disk('local')->allFiles())->toBe([])
            ->and(Storage::disk('local')->allDirectories())->toBe(['characters']);
    });
});

describe('folder entries', function (): void {
    it('skips subfolders and symbolic links, listing them, and never follows a link', function (): void {
        $folder = cogwickFolder();
        $outside = CharacterFixtures::cogwickFolder();
        $linked = CharacterFixtures::png(32, 18, 41);
        file_put_contents("{$outside}/elsewhere.png", $linked);
        mkdir("{$folder}/extras");
        file_put_contents("{$folder}/extras/cogwick-folha-3.png", CharacterFixtures::png(32, 18, 40));
        symlink("{$outside}/elsewhere.png", "{$folder}/cogwick-folha-link.png");
        symlink($outside, "{$folder}/mais-imagens");

        $this->artisan('pipeline:character-import', ['folder' => $folder, '--name' => 'Cogwick', '--force' => true])
            ->expectsOutputToContain('Ignorado: cogwick-folha-link.png (é um link simbólico; links não são seguidos).')
            ->expectsOutputToContain('Ignorado: extras (é uma pasta; subpastas não são lidas).')
            ->expectsOutputToContain('Ignorado: mais-imagens (é um link simbólico; links não são seguidos).')
            ->assertSuccessful();

        $hashes = importedCharacter('Cogwick')->images()->pluck('sha256')->all();

        expect($hashes)->toHaveCount(6)
            ->not->toContain(hash('sha256', CharacterFixtures::png(32, 18, 40)))
            ->not->toContain(hash('sha256', $linked));
    });
});

describe('--character (update an existing reference character)', function (): void {
    it('adds new images, keeps existing ones, approves the folder choice and updates the bible', function (): void {
        $character = CharacterFixtures::readyReferenceCharacter(['name' => 'Cogwick', 'bible' => 'old']);
        $oldSheet = $character->approvedImage(CharacterImageRole::Sheet);
        app(CharacterImages::class)->add($character, CharacterImageRole::Set, CharacterFixtures::png(32, 18, 21), 'oficina antiga');

        $this->artisan('pipeline:character-import', ['folder' => cogwickFolder(), '--character' => $character->getKey(), '--force' => true])
            ->expectsOutputToContain('Atualizar «Cogwick»')
            ->expectsOutputToContain('cogwick-oficina-2.png (já no personagem)')
            ->expectsOutputToContain('Personagem atualizado «Cogwick»')
            ->assertSuccessful();

        $character->refresh();

        expect($character->bible)->toBe(CharacterFixtures::bible())
            ->and($character->expressionCodes())->toBe(['E1', 'E2', 'G1'])
            ->and($character->images()->count())->toBe(2 + 1 + 5)
            ->and($oldSheet?->fresh()?->approved)->toBeFalse()
            ->and($character->approvedImage(CharacterImageRole::Sheet)?->label)->toBe('folha 1')
            ->and($character->images()->where('label', 'oficina antiga')->sole()->approved)->toBeFalse();
    });

    it('accepts a folder without sheet or set when the character already has approved ones, keeping the bible', function (): void {
        $character = CharacterFixtures::readyReferenceCharacter(['name' => 'Cogwick', 'bible' => 'old']);
        $folder = cogwickFolder([
            'cogwick-folha-APROVADA.png' => null, 'cogwick-folha-1.png' => null, 'cogwick-folha-2.png' => null,
            'cogwick-oficina-APROVADA.png' => null, 'cogwick-oficina-1.png' => null, 'cogwick-oficina-2.png' => null,
            'biblia-cogwick.md' => null,
        ]);

        $this->artisan('pipeline:character-import', ['folder' => $folder, '--character' => $character->getKey(), '--force' => true])
            ->expectsOutputToContain('Bíblia: nenhuma na pasta (a atual fica como está).')
            ->assertSuccessful();

        expect($character->refresh()->bible)->toBe('old')
            ->and($character->isReady())->toBeTrue()
            ->and($character->approvedImage(CharacterImageRole::PortraitWide))->not->toBeNull();
    });

    it('refuses bytes the character already has under another role, naming both roles', function (): void {
        $character = CharacterFixtures::readyReferenceCharacter(['name' => 'Cogwick', 'bible' => 'old']);
        $before = Storage::disk('local')->allFiles();
        // The character's approved set (seed 2) appears in the folder named as a sheet.
        $folder = cogwickFolder(['cogwick-folha-3.png' => CharacterFixtures::png(seed: 2)]);

        $this->artisan('pipeline:character-import', ['folder' => $folder, '--character' => $character->getKey(), '--force' => true])
            ->expectsOutputToContain('cogwick-folha-3.png: o personagem já tem esta imagem como «Cenário»; na pasta ela seria «Folha de personagem».')
            ->assertFailed();

        expect($character->images()->count())->toBe(2)
            ->and($character->refresh()->bible)->toBe('old')
            ->and(Storage::disk('local')->allFiles())->toBe($before);
    });

    it('rolls back an update that fails after an approval: approvals, bible and images unchanged, new files removed', function (): void {
        $character = CharacterFixtures::readyReferenceCharacter(['name' => 'Cogwick', 'bible' => 'old']);
        $oldSheet = $character->approvedImage(CharacterImageRole::Sheet);
        $oldSet = $character->approvedImage(CharacterImageRole::Set);
        $before = Storage::disk('local')->allFiles();
        $approvedBeforeFailure = false;

        // Plan order: folha 1 (created, then approved), folha 2, oficina 1 → the third creation fails.
        $created = 0;
        CharacterImage::created(function () use (&$created, &$approvedBeforeFailure, $oldSheet): void {
            if (++$created === 3) {
                // The folder's sheet is approved by now, so the old one is not (inside the transaction).
                $approvedBeforeFailure = $oldSheet?->fresh()?->approved === false;

                throw new RuntimeException('disk exploded');
            }
        });

        $this->artisan('pipeline:character-import', ['folder' => cogwickFolder(), '--character' => $character->getKey(), '--force' => true])
            ->expectsOutputToContain('A importação falhou e nada foi gravado: disk exploded')
            ->assertFailed();

        expect($approvedBeforeFailure)->toBeTrue()
            ->and($character->refresh()->bible)->toBe('old')
            ->and($character->images()->count())->toBe(2)
            ->and($oldSheet?->fresh()?->approved)->toBeTrue()
            ->and($oldSet?->fresh()?->approved)->toBeTrue()
            ->and(Storage::disk('local')->allFiles())->toBe($before)
            ->and(Storage::disk('local')->directories('characters'))->toBe(['characters/'.$character->getKey()]);
    });

    it('refuses a sprites or soft-deleted character', function (): void {
        $sprites = Character::factory()->create(['name' => 'Sprites']);
        $trashed = Character::factory()->reference()->create(['name' => 'Gone']);
        $trashed->delete();

        $this->artisan('pipeline:character-import', ['folder' => cogwickFolder(), '--character' => $sprites->getKey(), '--force' => true])
            ->expectsOutputToContain('é do tipo sprites')
            ->assertFailed();

        $this->artisan('pipeline:character-import', ['folder' => cogwickFolder(), '--character' => $trashed->getKey(), '--force' => true])
            ->expectsOutputToContain('foi excluído')
            ->assertFailed();

        expect(CharacterImage::query()->count())->toBe(0);
    });

    it('allows the name of a soft-deleted character for a new one', function (): void {
        Character::factory()->reference()->create(['name' => 'Cogwick'])->delete();

        $this->artisan('pipeline:character-import', ['folder' => cogwickFolder(), '--name' => 'Cogwick', '--force' => true])
            ->assertSuccessful();

        expect(Character::withTrashed()->where('name', 'Cogwick')->count())->toBe(2);
    });
});
