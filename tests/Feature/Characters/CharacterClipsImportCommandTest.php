<?php

declare(strict_types=1);

use App\Console\Commands\CharacterClipsImportCommand;
use App\Domain\Characters\CharacterClipFolderImport;
use App\Models\Character;
use App\Models\CharacterClip;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ClipFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    ClipFakes::fakeProbe();
});

afterEach(function (): void {
    ClipFakes::removeFolders();
});

/**
 * A folder like the Flow export: clips with codes in the name, a copy of one, a clip with an unknown code, a text file,
 * a dot file, a subfolder and a symbolic link.
 */
function t18aClipFolder(): string
{
    $directory = ClipFakes::folder([
        'C01-segura-o-cabo-E1-G1.mp4' => 'clip-1',
        'copia de C01-segura-o-cabo-E1-G1.mp4' => 'clip-1',
        'c02_sorri_e2.MOV' => 'clip-2',
        'C03-X9-aponta.webm' => 'clip-3',
        'notas.txt' => 'nada',
        '.DS_Store' => 'x',
    ]);
    File::ensureDirectoryExists("{$directory}/subpasta");
    file_put_contents("{$directory}/subpasta/C09-E1.mp4", 'nested');
    symlink("{$directory}/subpasta/C09-E1.mp4", "{$directory}/link-E1.mp4");

    return $directory;
}

/**
 * @return array<string, list<string>> label → codes
 */
function t18aClipCodes(Character $character): array
{
    return $character->clips()->get()->mapWithKeys(fn (CharacterClip $clip): array => [(string) $clip->label => $clip->codes])->sortKeys()->all();
}

describe('pipeline:character-clips-import (decision 104)', function (): void {
    it('imports every video of the folder with codes from the name, labels and one clip per content', function (): void {
        $character = Character::factory()->reference()->create(['name' => 'Professor Cogwick']);
        $folder = t18aClipFolder();

        $this->artisan('pipeline:character-clips-import', ['folder' => $folder, '--character' => $character->getKey(), '--codes-from-name' => true, '--force' => true])
            ->expectsOutputToContain('Ignorado: link-E1.mp4 (é um link simbólico; links não são seguidos).')
            ->expectsOutputToContain('Ignorado: notas.txt (não é um vídeo MP4, MOV ou WebM).')
            ->expectsOutputToContain('Ignorado: subpasta (é uma pasta; subpastas não são lidas).')
            ->expectsOutputToContain('Aviso: C01-segura-o-cabo-E1-G1.mp4: «C01» não é código do personagem; ignorado.')
            ->expectsOutputToContain('Aviso: C03-X9-aponta.webm: «X9» não é código do personagem; ignorado.')
            ->expectsOutputToContain('3 clipe(s) importado(s) para «Professor Cogwick»; o banco tem 3 clipe(s).')
            ->assertSuccessful();

        $clips = $character->clips()->get();
        expect(t18aClipCodes($character))->toBe([
            'C01 segura o cabo E1 G1' => ['E1', 'G1'],
            'C03 X9 aponta' => [],
            'c02 sorri e2' => ['E2'],
        ])
            ->and($clips->pluck('path')->every(fn (string $path): bool => str_starts_with($path, 'characters/'.$character->getKey().'/clips/')))->toBeTrue()
            ->and(collect(Storage::disk('local')->allFiles('characters/'.$character->getKey().'/clips'))->sort()->values()->all())
            ->toBe($clips->pluck('path')->sort()->values()->all())
            ->and(ClipFakes::probeRequests())->toHaveCount(3);
    });

    it('imports without codes unless --codes-from-name', function (): void {
        $character = Character::factory()->reference()->create();

        $this->artisan('pipeline:character-clips-import', ['folder' => t18aClipFolder(), '--character' => $character->getKey(), '--force' => true])
            ->assertSuccessful();

        expect($character->clips()->get()->pluck('codes')->unique()->values()->all())->toBe([[]]);
    });

    it('asks for confirmation and writes nothing when declined', function (): void {
        $character = Character::factory()->reference()->create();

        $this->artisan('pipeline:character-clips-import', ['folder' => t18aClipFolder(), '--character' => $character->getKey()])
            ->expectsConfirmation(CharacterClipsImportCommand::CONFIRMATION, 'no')
            ->expectsOutputToContain('Nada foi gravado.')
            ->assertSuccessful();

        expect(CharacterClip::query()->count())->toBe(0)
            ->and(ClipFakes::probeRequests())->toBe([])
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    });

    it('skips clips already in the bank', function (): void {
        $character = Character::factory()->reference()->create();
        $folder = ClipFakes::folder(['a-E1.mp4' => 'clip-a']);
        $this->artisan('pipeline:character-clips-import', ['folder' => $folder, '--character' => $character->getKey(), '--force' => true])->assertSuccessful();

        $this->artisan('pipeline:character-clips-import', ['folder' => $folder, '--character' => $character->getKey(), '--force' => true])
            ->expectsOutputToContain('(já no banco)')
            ->expectsOutputToContain('Nenhum clipe novo nesta pasta: nada a importar.')
            ->assertSuccessful();

        expect(CharacterClip::query()->count())->toBe(1);
    });

    it('rolls back every clip and file when one probe fails', function (): void {
        ClipFakes::fakeProbe(fn (Request $request, int $number): mixed => $number === 2
            ? Http::response(['error' => ['code' => 'invalid_media', 'message' => 'no video stream']], 422)
            : Http::response(ClipFakes::probe()));
        $character = Character::factory()->reference()->create();

        $this->artisan('pipeline:character-clips-import', ['folder' => t18aClipFolder(), '--character' => $character->getKey(), '--force' => true])
            ->expectsOutputToContain('A importação falhou e nada foi gravado: O arquivo não tem vídeo legível')
            ->assertFailed();

        expect(CharacterClip::query()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    });

    it('rolls back the moved files when recording fails inside the transaction', function (): void {
        $character = Character::factory()->reference()->create();
        $import = app(CharacterClipFolderImport::class);
        $plan = $import->plan(ClipFakes::folder(['a.mp4' => 'clip-a', 'b.mp4' => 'clip-b']), $character);

        CharacterClip::creating(function (CharacterClip $clip): void {
            if (CharacterClip::query()->count() === 1) {
                throw new RuntimeException('database went away');
            }
        });

        expect(fn () => $import->run($plan, $character))->toThrow(RuntimeException::class, 'database went away');
        expect(CharacterClip::query()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    });

    it('stops when a file changed after the summary', function (): void {
        $character = Character::factory()->reference()->create();
        $folder = ClipFakes::folder(['a.mp4' => 'clip-a']);
        $import = app(CharacterClipFolderImport::class);
        $plan = $import->plan($folder, $character);
        file_put_contents("{$folder}/a.mp4", 'other bytes');

        expect(fn () => $import->run($plan, $character))->toThrow(RuntimeException::class, 'O arquivo a.mp4 mudou durante a importação; rode de novo.');
        expect(Storage::disk('local')->allFiles())->toBe([]);
    });

    it('refuses a missing folder, a missing or wrong character', function (array $options, string $message): void {
        $sprites = Character::factory()->create(['name' => 'Max']);
        $options = array_map(fn (mixed $value): mixed => $value === 'SPRITES' ? $sprites->getKey() : $value, $options);

        $this->artisan('pipeline:character-clips-import', ['folder' => $options['folder'] ?? ClipFakes::folder([]), ...array_diff_key($options, ['folder' => true])])
            ->expectsOutputToContain($message)
            ->assertFailed();
    })->with([
        'missing folder' => [['folder' => '/nao/existe', '--character' => 'x'], 'Pasta não encontrada: /nao/existe'],
        'no character' => [[], 'Use --character=<id>'],
        'unknown character' => [['--character' => '019af3c2-0000-7000-8000-000000000000'], 'Personagem não encontrado'],
        'sprites character' => [['--character' => 'SPRITES'], 'é do tipo sprites'],
    ]);

    it('reads code-shaped tokens and labels from file names', function (): void {
        expect(CharacterClipFolderImport::codeTokens('C03_g1-E2 e12.mp4'))->toBe(['C03', 'G1', 'E2', 'E12'])
            ->and(CharacterClipFolderImport::codeTokens('aponta.mp4'))->toBe([])
            ->and(CharacterClipFolderImport::label('C03-aponta_o--contrapeso.mp4'))->toBe('C03 aponta o contrapeso');
    });
});
