<?php

declare(strict_types=1);

use App\Domain\Characters\CharacterImageException;
use App\Domain\Characters\CharacterImages;
use App\Enums\CharacterImageRole;
use App\Enums\CharacterKind;
use App\Models\Channel;
use App\Models\Character;
use App\Models\CharacterImage;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\CharacterFixtures;

beforeEach(function (): void {
    Storage::fake('local');
});

function characterImages(): CharacterImages
{
    return app(CharacterImages::class);
}

describe('migration and model (decision 100)', function (): void {
    it('defaults kind to sprites, in the database and in memory', function (): void {
        $id = Str::uuid7()->toString();
        DB::table('characters')->insert([
            'id' => $id,
            'name' => 'Old',
            'bible' => 'x',
            'sprite_disk' => 'local',
            'sprite_path' => 'characters/old',
            'poses' => json_encode(['poses' => ['neutral'], 'mouths' => ['A']]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        expect(Character::query()->findOrFail($id)->kind)->toBe(CharacterKind::Sprites)
            ->and((new Character)->kind)->toBe(CharacterKind::Sprites)
            ->and(Character::factory()->create()->kind)->toBe(CharacterKind::Sprites);
    });

    it('stores a reference character without sprite columns, with expressions and prompt suffix', function (): void {
        $character = Character::factory()->reference()->create()->refresh();

        expect($character->kind)->toBe(CharacterKind::Reference)
            ->and($character->sprite_disk)->toBeNull()
            ->and($character->poses)->toBeNull()
            ->and($character->expressionCodes())->toBe(['E1', 'E2', 'G1'])
            ->and($character->expressionDescriptions()['G1'])->toBe('Aponta com o indicador para uma peça')
            ->and($character->prompt_suffix)->toBe('Same character, same workshop. No text, no logos.');
    });

    it('skips malformed expression entries', function (): void {
        $character = Character::factory()->reference()->make([
            'expressions' => [['code' => 'E1', 'description' => 'a'], ['description' => 'no code'], 'x', ['code' => 'E1', 'description' => 'dup']],
        ]);

        expect($character->expressionDescriptions())->toBe(['E1' => 'a']);
    });

    it('has the role and kind enum cases in the MySQL enums', function (): void {
        $type = fn (string $table, string $column): string => (string) DB::selectOne("SHOW COLUMNS FROM `{$table}` WHERE Field = '{$column}'")->Type;

        expect($type('characters', 'kind'))->toBe("enum('sprites','reference')")
            ->and($type('character_images', 'role'))->toBe("enum('sheet','set','portrait_square','portrait_wide')")
            ->and(array_map(fn (CharacterKind $kind): string => $kind->value, CharacterKind::cases()))->toBe(['sprites', 'reference'])
            ->and(array_map(fn (CharacterImageRole $role): string => $role->value, CharacterImageRole::cases()))
            ->toBe(['sheet', 'set', 'portrait_square', 'portrait_wide']);
    });

    it('labels the roles in pt_BR', function (): void {
        expect(CharacterImageRole::options())->toBe([
            'sheet' => 'Folha de personagem',
            'set' => 'Cenário',
            'portrait_square' => 'Retrato 1:1',
            'portrait_wide' => 'Retrato 16:9',
        ]);
    });

    it('keeps the images when the character is soft-deleted and cascades on a hard delete', function (): void {
        $character = CharacterFixtures::readyReferenceCharacter();
        $character->delete();

        expect(CharacterImage::query()->where('character_id', $character->getKey())->count())->toBe(2)
            ->and(CharacterImage::query()->firstOrFail()->character?->is($character))->toBeTrue();

        $character->forceDelete();

        expect(CharacterImage::query()->count())->toBe(0);
    });

    it('refuses the same sha256 twice in a character at the database level', function (): void {
        $image = CharacterImage::factory()->create();

        expect(fn () => CharacterImage::factory()->create(['character_id' => $image->character_id, 'sha256' => $image->sha256]))
            ->toThrow(QueryException::class);
    });
});

describe('adding images', function (): void {
    it('reads width, height and MIME type and stores the file under characters/<id>/<role>-<ulid>.<ext>', function (string $bytes, int $width, int $height, string $mime, string $extension): void {
        $character = Character::factory()->reference()->create();

        $image = characterImages()->add($character, CharacterImageRole::Set, $bytes, '  oficina 2 ');

        expect($image->width)->toBe($width)
            ->and($image->height)->toBe($height)
            ->and($image->mime)->toBe($mime)
            ->and($image->sha256)->toBe(hash('sha256', $bytes))
            ->and($image->approved)->toBeFalse()
            ->and($image->label)->toBe('oficina 2')
            ->and($image->disk)->toBe('local')
            ->and($image->path)->toMatch('#^characters/'.$character->getKey().'/set-[0-9a-z]{26}\.'.$extension.'$#')
            ->and(Storage::disk('local')->get($image->path))->toBe($bytes);
    })->with([
        'png' => [CharacterFixtures::png(40, 30), 40, 30, 'image/png', 'png'],
        'jpeg' => [CharacterFixtures::jpeg(40, 30), 40, 30, 'image/jpeg', 'jpg'],
        'webp' => [CharacterFixtures::webp(), 1, 1, 'image/webp', 'webp'],
    ]);

    it('returns the existing row for the same bytes, without a second file', function (): void {
        $character = Character::factory()->reference()->create();
        $bytes = CharacterFixtures::png();

        $first = characterImages()->add($character, CharacterImageRole::Sheet, $bytes, 'folha 1');
        $second = characterImages()->add($character, CharacterImageRole::Sheet, $bytes, 'folha aprovada');

        expect($second->is($first))->toBeTrue()
            ->and($second->wasRecentlyCreated)->toBeFalse()
            ->and($second->label)->toBe('folha 1')
            ->and(CharacterImage::query()->count())->toBe(1)
            ->and(Storage::disk('local')->allFiles())->toBe([$first->path]);
    });

    it('accepts the same bytes in another character', function (): void {
        $bytes = CharacterFixtures::png();
        characterImages()->add(Character::factory()->reference()->create(), CharacterImageRole::Sheet, $bytes);
        characterImages()->add(Character::factory()->reference()->create(), CharacterImageRole::Sheet, $bytes);

        expect(CharacterImage::query()->count())->toBe(2)
            ->and(Storage::disk('local')->allFiles())->toHaveCount(2);
    });

    it('refuses what is not a PNG, JPEG or WebP image, empty files and files over 20 MB', function (string $bytes, string $message): void {
        $character = Character::factory()->reference()->create();

        expect(fn () => characterImages()->add($character, CharacterImageRole::Sheet, $bytes))
            ->toThrow(CharacterImageException::class, $message);

        expect(CharacterImage::query()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    })->with([
        'text' => ['not an image', 'Formato de imagem não aceito: envie PNG, JPEG ou WebP.'],
        'gif' => [base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'), 'Formato de imagem não aceito'],
        'empty' => ['', 'O arquivo da imagem está vazio.'],
        'too large' => [str_repeat('x', 20 * 1024 * 1024 + 1), 'o máximo é 20 MB'],
    ]);
});

describe('approving', function (): void {
    it('approves one image and un-approves the other of the same role, leaving other roles alone', function (): void {
        $character = Character::factory()->reference()->create();
        $sheet1 = characterImages()->add($character, CharacterImageRole::Sheet, CharacterFixtures::png(seed: 1));
        $sheet2 = characterImages()->add($character, CharacterImageRole::Sheet, CharacterFixtures::png(seed: 2));
        $set = characterImages()->add($character, CharacterImageRole::Set, CharacterFixtures::png(seed: 3));

        characterImages()->approve($set);
        characterImages()->approve($sheet1);
        characterImages()->approve($sheet2);

        expect($sheet1->refresh()->approved)->toBeFalse()
            ->and($sheet2->refresh()->approved)->toBeTrue()
            ->and($set->refresh()->approved)->toBeTrue()
            ->and($character->approvedImage(CharacterImageRole::Sheet)?->is($sheet2))->toBeTrue()
            ->and(CharacterImage::query()->where('approved', true)->count())->toBe(2);
    });
});

describe('isReady', function (): void {
    it('needs an approved sheet and an approved set for a reference character', function (): void {
        $character = Character::factory()->reference()->create();
        $sheet = characterImages()->add($character, CharacterImageRole::Sheet, CharacterFixtures::png(seed: 1));
        $set = characterImages()->add($character, CharacterImageRole::Set, CharacterFixtures::png(seed: 2));
        characterImages()->approve(characterImages()->add($character, CharacterImageRole::PortraitSquare, CharacterFixtures::png(seed: 3)));

        expect($character->isReady())->toBeFalse();

        characterImages()->approve($sheet);
        expect($character->isReady())->toBeFalse();

        characterImages()->approve($set);
        expect($character->isReady())->toBeTrue()
            ->and($character->load('images')->isReady())->toBeTrue();
    });

    it('keeps sprites characters ready as today (sprite folder and poses)', function (): void {
        expect(Character::factory()->create()->isReady())->toBeTrue()
            ->and(Character::factory()->make(['poses' => ['poses' => [], 'mouths' => ['A']]])->isReady())->toBeFalse();
    });
});

describe('deleting', function (): void {
    it('deletes the row and the file', function (): void {
        $character = Character::factory()->reference()->create();
        $image = characterImages()->add($character, CharacterImageRole::Sheet, CharacterFixtures::png());

        characterImages()->delete($image);

        expect(CharacterImage::query()->count())->toBe(0)
            ->and(Storage::disk('local')->exists($image->path))->toBeFalse();
    });

    it('refuses the approved sheet or set of a reference character used by a channel', function (CharacterImageRole $role): void {
        $character = CharacterFixtures::readyReferenceCharacter();
        Channel::factory()->withCharacter($character)->create();
        $image = $character->approvedImage($role);

        expect(fn () => characterImages()->delete($image))->toThrow(
            CharacterImageException::class,
            "Esta é a imagem aprovada («{$role->label()}») de um personagem usado por um canal: aprove outra opção antes de excluí-la.",
        );

        expect($image?->fresh())->not->toBeNull()
            ->and(Storage::disk('local')->exists((string) $image?->path))->toBeTrue();
    })->with([CharacterImageRole::Sheet, CharacterImageRole::Set]);

    it('also refuses it when the only channel using the character is soft-deleted', function (): void {
        $character = CharacterFixtures::readyReferenceCharacter();
        Channel::factory()->withCharacter($character)->create()->delete();
        $image = $character->approvedImage(CharacterImageRole::Sheet);

        expect(fn () => characterImages()->delete($image))->toThrow(
            CharacterImageException::class,
            'Esta é a imagem aprovada («Folha de personagem») de um personagem usado por um canal: aprove outra opção antes de excluí-la.',
        );

        expect($image?->fresh())->not->toBeNull();
    });

    it('allows deleting an approved image when no channel uses the character, and options and portraits always', function (): void {
        $character = CharacterFixtures::readyReferenceCharacter();
        $option = characterImages()->add($character, CharacterImageRole::Sheet, CharacterFixtures::png(seed: 9));
        $portrait = characterImages()->approve(characterImages()->add($character, CharacterImageRole::PortraitWide, CharacterFixtures::png(seed: 8)));

        characterImages()->delete($character->approvedImage(CharacterImageRole::Set) ?? throw new RuntimeException);

        Channel::factory()->withCharacter($character)->create();
        characterImages()->delete($option);
        characterImages()->delete($portrait);

        expect(CharacterImage::query()->pluck('role')->all())->toBe([CharacterImageRole::Sheet]);
    });
});
