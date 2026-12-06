<?php

declare(strict_types=1);

use App\Domain\Characters\CharacterImages;
use App\Enums\CharacterImageRole;
use App\Enums\CharacterKind;
use App\Filament\Resources\Channels\Pages\EditChannel;
use App\Filament\Resources\Channels\Schemas\ChannelForm;
use App\Filament\Resources\Characters\CharacterResource;
use App\Filament\Resources\Characters\Pages\CreateCharacter;
use App\Filament\Resources\Characters\Pages\EditCharacter;
use App\Filament\Resources\Characters\Pages\ListCharacters;
use App\Filament\Resources\Characters\Pages\ViewCharacter;
use App\Filament\Resources\Characters\RelationManagers\ImagesRelationManager;
use App\Filament\Resources\Scripts\ScriptResource;
use App\Models\Channel;
use App\Models\Character;
use App\Models\CharacterImage;
use App\Models\User;
use Database\Seeders\TemplateSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\CharacterFixtures;
use Tests\Support\ScriptFixtures;

beforeEach(function (): void {
    Storage::fake('local');
    $this->actingAs(User::factory()->create());
});

function characterImageService(): CharacterImages
{
    return app(CharacterImages::class);
}

/**
 * Every notification sent so far, in order.
 *
 * @return list<Notification>
 */
function characterPanelNotifications(): array
{
    app(NotificationMailbox::class)->flush();

    $notifications = new Notifications;
    $notifications->mount();
    $notifications->pullNotifications();

    return $notifications->notifications->values()->all();
}

describe('form (decision 100)', function (): void {
    it('creates a reference character with bible, expressions and prompt suffix, without sprite fields', function (): void {
        Livewire::test(CreateCharacter::class)
            ->fillForm(['kind' => 'reference'])
            ->assertFormFieldHidden('sprite_path')
            ->assertFormFieldVisible('prompt_suffix')
            ->fillForm([
                'name' => 'Professor Cogwick',
                'bible' => "# Cogwick\n\nInventor.",
                'expressions' => [
                    ['code' => 'E1', 'description' => 'Atento'],
                    ['code' => 'G1', 'description' => 'Aponta para uma peça'],
                ],
                'prompt_suffix' => 'Same character. No text.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $character = Character::query()->sole();

        expect($character->kind)->toBe(CharacterKind::Reference)
            ->and($character->bible)->toBe("# Cogwick\n\nInventor.")
            ->and($character->expressions)->toBe([
                ['code' => 'E1', 'description' => 'Atento'],
                ['code' => 'G1', 'description' => 'Aponta para uma peça'],
            ])
            ->and($character->prompt_suffix)->toBe('Same character. No text.')
            ->and($character->sprite_disk)->toBeNull()
            ->and($character->sprite_path)->toBeNull()
            ->and($character->poses)->toBeNull();
    });

    it('validates expression codes and descriptions', function (array $expressions, string $field, string $rule): void {
        Livewire::test(CreateCharacter::class)
            ->fillForm(['kind' => 'reference', 'name' => 'X', 'bible' => 'x', 'expressions' => $expressions])
            ->call('create')
            ->assertHasFormErrors(["expressions.{$field}" => $rule]);

        expect(Character::query()->count())->toBe(0);
    })->with([
        'lower case code' => [['a' => ['code' => 'e1', 'description' => 'x']], 'a.code', 'regex'],
        'three digits' => [['a' => ['code' => 'E123', 'description' => 'x']], 'a.code', 'regex'],
        'empty description' => [['a' => ['code' => 'E1', 'description' => '']], 'a.description', 'required'],
        'long description' => [['a' => ['code' => 'E1', 'description' => str_repeat('d', 301)]], 'a.description', 'max'],
    ]);

    it('refuses a repeated expression code', function (): void {
        $errors = Livewire::test(CreateCharacter::class)
            ->fillForm(['kind' => 'reference', 'name' => 'X', 'bible' => 'x', 'expressions' => [
                'a' => ['code' => 'E1', 'description' => 'x'],
                'b' => ['code' => 'E1', 'description' => 'y'],
            ]])
            ->call('create')
            ->errors();

        expect($errors->toArray())->toHaveKey('data.expressions.a.code')
            ->and($errors->first('data.expressions.a.code'))->toBe('Código repetido.')
            ->and(Character::query()->count())->toBe(0);
    });

    it('refuses a bible over 512 KB, counted in bytes', function (): void {
        // 262 145 characters, 524 290 bytes: a character limit would let it through.
        $component = Livewire::test(CreateCharacter::class)
            ->fillForm(['kind' => 'reference', 'name' => 'X', 'bible' => str_repeat('é', 262_145)])
            ->call('create');

        expect($component->errors()->first('data.bible'))->toBe('A bíblia tem 513 KB; o máximo é 512 KB.')
            ->and(Character::query()->count())->toBe(0);
    });

    it('saves a bible above the 64 KB of a text column', function (): void {
        $bible = "# Cogwick\n\n".str_repeat("Linha da bíblia com acentos: ção.\n", 4_000).'Fim.';

        Livewire::test(CreateCharacter::class)
            ->fillForm(['kind' => 'reference', 'name' => 'X', 'bible' => $bible])
            ->call('create')
            ->assertHasNoFormErrors();

        expect(strlen($bible))->toBeGreaterThan(65_535)
            ->and(Character::query()->sole()->bible)->toBe($bible);
    });

    it('fills the bible from an uploaded .md file', function (): void {
        Livewire::test(CreateCharacter::class)
            ->fillForm(['kind' => 'reference'])
            ->fillForm(['bible_file' => UploadedFile::fake()->createWithContent('biblia-cogwick.md', "\xEF\xBB\xBF# Bíblia\n\n| E1 | Atento |")])
            ->assertSchemaStateSet(['bible' => "# Bíblia\n\n| E1 | Atento |"])
            ->assertNotified('Bíblia carregada do arquivo');
    });

    it('refuses a bible upload that is not a .md text', function (): void {
        Livewire::test(CreateCharacter::class)
            ->fillForm(['kind' => 'reference', 'bible' => 'kept'])
            ->fillForm(['bible_file' => UploadedFile::fake()->createWithContent('photo.png', CharacterFixtures::png())])
            ->assertSchemaStateSet(['bible' => 'kept'])
            ->assertNotified('Arquivo não carregado');
    });

    it('keeps the hidden fields of the other kind when the kind changes', function (): void {
        $character = Character::factory()->withPoses(['neutral'])->create(['sprite_path' => 'characters/max']);

        Livewire::test(EditCharacter::class, ['record' => $character->getRouteKey()])
            ->fillForm(['kind' => 'reference', 'expressions' => [['code' => 'E1', 'description' => 'Atento']]])
            ->assertFormFieldHidden('confirm_kind_change')
            ->call('save')
            ->assertHasNoFormErrors();

        $character->refresh();

        expect($character->kind)->toBe(CharacterKind::Reference)
            ->and($character->sprite_path)->toBe('characters/max')
            ->and($character->poses['poses'] ?? null)->toBe(['neutral']);

        Livewire::test(EditCharacter::class, ['record' => $character->getRouteKey()])
            ->fillForm(['kind' => 'sprites'])
            ->assertSchemaStateSet(['sprite_path' => 'characters/max'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($character->refresh()->kind)->toBe(CharacterKind::Sprites)
            ->and($character->expressionCodes())->toBe(['E1']);
    });

    it('asks for confirmation to change the kind after images exist', function (): void {
        $character = CharacterFixtures::readyReferenceCharacter();

        $component = Livewire::test(EditCharacter::class, ['record' => $character->getRouteKey()])
            ->fillForm(['kind' => 'sprites', 'sprite_disk' => 'local', 'sprite_path' => 'characters/x', 'poses' => ['poses' => ['neutral'], 'mouths' => ['A']]])
            ->assertFormFieldVisible('confirm_kind_change')
            ->call('save')
            ->assertHasFormErrors(['confirm_kind_change' => 'accepted']);

        expect($character->refresh()->kind)->toBe(CharacterKind::Reference)
            ->and($component->errors()->first('data.confirm_kind_change'))->toBe('Este personagem já tem imagens: confirme a troca de tipo.');

        $component->fillForm(['confirm_kind_change' => true])->call('save')->assertHasNoFormErrors();

        expect($character->refresh()->kind)->toBe(CharacterKind::Sprites)
            ->and($character->images()->count())->toBe(2);
    });
});

describe('images relation manager', function (): void {
    it('is shown only for reference characters', function (): void {
        expect(ImagesRelationManager::canViewForRecord(Character::factory()->reference()->create(), EditCharacter::class))->toBeTrue()
            ->and(ImagesRelationManager::canViewForRecord(Character::factory()->create(), EditCharacter::class))->toBeFalse();
    });

    it('uploads several images for a role, deduplicating by content', function (): void {
        $character = Character::factory()->reference()->create();

        Livewire::test(ImagesRelationManager::class, ['ownerRecord' => $character, 'pageClass' => EditCharacter::class])
            ->callAction(TestAction::make('upload')->table(), [
                'role' => 'sheet',
                'files' => [
                    UploadedFile::fake()->createWithContent('folha-1.png', CharacterFixtures::png(40, 20, 1)),
                    UploadedFile::fake()->createWithContent('folha-2.png', CharacterFixtures::png(40, 20, 2)),
                    UploadedFile::fake()->createWithContent('folha-1-copia.png', CharacterFixtures::png(40, 20, 1)),
                ],
                'label' => 'opções',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Imagens enviadas');

        $images = $character->images()->get();

        expect($images)->toHaveCount(2)
            ->and($images->pluck('role')->unique()->all())->toBe([CharacterImageRole::Sheet])
            ->and($images->pluck('label')->unique()->all())->toBe(['opções'])
            ->and($images->every(fn (CharacterImage $image): bool => $image->width === 40 && $image->height === 20 && ! $image->approved))->toBeTrue()
            ->and(Storage::disk('local')->allFiles('characters/'.$character->getKey()))->toHaveCount(2);
    });

    it('reports a refused file and keeps the others', function (): void {
        $character = Character::factory()->reference()->create();

        Livewire::test(ImagesRelationManager::class, ['ownerRecord' => $character, 'pageClass' => EditCharacter::class])
            ->callAction(TestAction::make('upload')->table(), [
                'role' => 'set',
                'files' => [
                    UploadedFile::fake()->createWithContent('oficina.png', CharacterFixtures::png()),
                    UploadedFile::fake()->createWithContent('fake.png', 'not an image'),
                ],
            ])
            ->assertNotified('Envio com problemas');

        expect($character->images()->count())->toBe(1);
    });

    it('says when the bytes are already another role of the character, adding nothing', function (): void {
        $character = Character::factory()->reference()->create();
        characterImageService()->add($character, CharacterImageRole::Set, CharacterFixtures::png(seed: 3));

        Livewire::test(ImagesRelationManager::class, ['ownerRecord' => $character, 'pageClass' => EditCharacter::class])
            ->callAction(TestAction::make('upload')->table(), [
                'role' => 'sheet',
                'files' => [UploadedFile::fake()->createWithContent('folha-<b>.png', CharacterFixtures::png(seed: 3))],
            ])
            ->assertHasNoActionErrors();

        $notifications = characterPanelNotifications();

        expect($notifications)->toHaveCount(1)
            ->and($notifications[0]->getTitle())->toBe('Envio com problemas')
            ->and((string) $notifications[0]->getBody())->toContain('folha-&lt;b&gt;.png: já está no personagem como «Cenário».')
            ->and($character->images()->pluck('role')->all())->toBe([CharacterImageRole::Set]);
    });

    it('accepts images above the Livewire default of 12 MB, up to 20 MB', function (): void {
        expect(config('livewire.temporary_file_upload.rules'))->toBe(['required', 'file', 'max:65536'])
            ->and(config('livewire.temporary_file_upload.max_upload_time'))->toBe(5)
            ->and(config('livewire.temporary_file_upload.preview_mimes'))->toContain('png', 'jpg', 'webp')
            ->and(config('livewire.payload.max_size'))->toBe(1024 * 1024);

        $character = Character::factory()->reference()->create();
        // A valid PNG header followed by padding: 15 MB on disk.
        $bytes = CharacterFixtures::png(40, 20, 1).str_repeat("\0", 15 * 1024 * 1024);

        Livewire::test(ImagesRelationManager::class, ['ownerRecord' => $character, 'pageClass' => EditCharacter::class])
            ->callAction(TestAction::make('upload')->table(), [
                'role' => 'sheet',
                'files' => [UploadedFile::fake()->createWithContent('folha-grande.png', $bytes)],
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Imagens enviadas');

        expect($character->images()->sole()->sha256)->toBe(hash('sha256', $bytes));
    });

    it('lists images with the size and the «Aprovada» badge, and approves one per role', function (): void {
        $character = Character::factory()->reference()->create();
        $first = characterImageService()->approve(characterImageService()->add($character, CharacterImageRole::Sheet, CharacterFixtures::png(40, 20, 1)));
        $second = characterImageService()->add($character, CharacterImageRole::Sheet, CharacterFixtures::png(40, 20, 2));

        Livewire::test(ImagesRelationManager::class, ['ownerRecord' => $character, 'pageClass' => EditCharacter::class])
            ->assertCanSeeTableRecords([$first, $second])
            ->assertTableColumnStateSet('dimensions', '40×20', $first)
            ->assertTableColumnFormattedStateSet('approved', 'Aprovada', $first)
            ->assertTableColumnFormattedStateSet('approved', 'Opção', $second)
            ->assertTableColumnStateSet('preview', $first->url, $first)
            ->assertActionHidden(TestAction::make('approve')->table($first))
            ->callAction(TestAction::make('approve')->table($second))
            ->assertNotified('Imagem aprovada');

        expect($first->refresh()->approved)->toBeFalse()
            ->and($second->refresh()->approved)->toBeTrue();
    });

    it('edits the label', function (): void {
        $character = Character::factory()->reference()->create();
        $image = characterImageService()->add($character, CharacterImageRole::Set, CharacterFixtures::png());

        Livewire::test(ImagesRelationManager::class, ['ownerRecord' => $character, 'pageClass' => EditCharacter::class])
            ->callAction(TestAction::make('edit')->table($image), ['label' => 'oficina 2'])
            ->assertHasNoActionErrors();

        expect($image->refresh()->label)->toBe('oficina 2');
    });

    it('deletes an image and its file, and refuses the approved sheet of a character in use', function (): void {
        $character = CharacterFixtures::readyReferenceCharacter();
        $option = characterImageService()->add($character, CharacterImageRole::Sheet, CharacterFixtures::png(seed: 7));
        Channel::factory()->withCharacter($character)->create();
        $sheet = $character->approvedImage(CharacterImageRole::Sheet);

        Livewire::test(ImagesRelationManager::class, ['ownerRecord' => $character, 'pageClass' => EditCharacter::class])
            ->callAction(TestAction::make('delete')->table($option))
            ->assertNotified('Imagem excluída')
            ->callAction(TestAction::make('delete')->table($sheet))
            ->assertNotified('Imagem não excluída');

        expect($option->fresh())->toBeNull()
            ->and(Storage::disk('local')->exists($option->path))->toBeFalse()
            ->and($sheet?->fresh())->not->toBeNull();
    });
});

describe('view page', function (): void {
    it('renders the bible as markdown without raw HTML or unsafe links', function (): void {
        $character = CharacterFixtures::readyReferenceCharacter([
            'bible' => "# Cogwick\n\n**Calmo**. <script>alert(1)</script> <img src=x onerror=alert(2)>\n\n[link](javascript:alert(3))",
        ]);

        $response = $this->get(CharacterResource::getUrl('view', ['record' => $character]))->assertOk();

        $response->assertSee('<h1>Cogwick</h1>', false)
            ->assertSee('<strong>Calmo</strong>', false)
            ->assertDontSee('<script>alert(1)', false)
            ->assertDontSee('<img src=x onerror', false)
            ->assertDontSee('javascript:alert(3)', false);
    });

    it('shows the approved sheet and set large, the portraits, and the other options collapsed', function (): void {
        $character = CharacterFixtures::readyReferenceCharacter();
        $portrait = characterImageService()->approve(characterImageService()->add($character, CharacterImageRole::PortraitSquare, CharacterFixtures::png(seed: 5)));
        $option = characterImageService()->add($character, CharacterImageRole::Sheet, CharacterFixtures::png(seed: 6), 'folha 2');

        $response = $this->get(CharacterResource::getUrl('view', ['record' => $character]))->assertOk();

        $response->assertSee((string) $character->approvedImage(CharacterImageRole::Sheet)?->url, false)
            ->assertSee((string) $character->approvedImage(CharacterImageRole::Set)?->url, false)
            ->assertSee($portrait->url, false)
            ->assertSee('Opções não aprovadas')
            ->assertSee($option->url, false)
            ->assertSee('folha 2 · 32×18')
            ->assertSee('E1')
            ->assertSee('Same character, same workshop. No text, no logos.')
            ->assertDontSee((string) $character->approvedImage(CharacterImageRole::Sheet)?->path, false)
            ->assertDontSee($option->path, false);

        Livewire::test(ViewCharacter::class, ['record' => $character->getRouteKey()])->assertOk();
    });
});

describe('list', function (): void {
    it('shows the kind and the «Pronto» badge', function (): void {
        $ready = CharacterFixtures::readyReferenceCharacter(['name' => 'A']);
        $incomplete = Character::factory()->reference()->create(['name' => 'B']);
        $sprites = Character::factory()->create(['name' => 'C']);

        Livewire::test(ListCharacters::class)
            ->assertTableColumnFormattedStateSet('kind', 'Referências (folha + cenário)', $ready)
            ->assertTableColumnFormattedStateSet('kind', 'Sprites (camadas + Rhubarb)', $sprites)
            ->assertTableColumnStateSet('ready', 'Pronto', $ready)
            ->assertTableColumnStateSet('ready', 'Incompleto', $incomplete)
            ->assertTableColumnStateSet('ready', 'Pronto', $sprites)
            ->assertTableColumnStateSet('poses_count', 3, $ready);
    });
});

describe('media route', function (): void {
    it('serves the image to the signed-in user with its MIME type', function (): void {
        $character = Character::factory()->reference()->create();
        $bytes = CharacterFixtures::jpeg();
        $image = characterImageService()->add($character, CharacterImageRole::PortraitWide, $bytes);

        expect($image->url)->toEndWith('/admin/media/character-images/'.$image->getKey());

        $response = $this->get($image->url)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        expect($response->baseResponse->getFile()->getContent())->toBe($bytes);
    });

    it('redirects guests to the login', function (): void {
        $image = characterImageService()->add(Character::factory()->reference()->create(), CharacterImageRole::Sheet, CharacterFixtures::png());
        auth()->logout();

        $this->get($image->url)->assertRedirect();
    });

    it('answers 404 for a missing file or an unknown id', function (): void {
        $image = characterImageService()->add(Character::factory()->reference()->create(), CharacterImageRole::Sheet, CharacterFixtures::png());
        Storage::disk('local')->delete($image->path);

        $this->get($image->url)->assertNotFound();
        $this->get(route('filament.admin.media.character-image', ['image' => '019af3c2-7b1c-7d2e-8f3a-000000000000']))->assertNotFound();
    });

    it('answers 404 for a stored MIME type outside PNG, JPEG and WebP, even with the file present', function (string $mime): void {
        $image = characterImageService()->add(Character::factory()->reference()->create(), CharacterImageRole::Sheet, CharacterFixtures::png());
        $image->forceFill(['mime' => $mime])->save();

        expect(Storage::disk('local')->exists($image->path))->toBeTrue();

        $this->get($image->url)->assertNotFound();
    })->with(['image/svg+xml', 'text/html', 'image/gif']);

    it('still serves the images of a soft-deleted character', function (): void {
        $character = Character::factory()->reference()->create();
        $image = characterImageService()->add($character, CharacterImageRole::Sheet, CharacterFixtures::png());
        $character->delete();

        $this->get($image->url)->assertOk()->assertHeader('Content-Type', 'image/png');
    });
});

describe('script revision page', function (): void {
    it('shows pose and emotion codes with their descriptions for a reference character', function (): void {
        (new TemplateSeeder)->run();
        Channel::factory()->withCharacter(CharacterFixtures::readyReferenceCharacter(['name' => 'Cogwick']))->create([
            'id' => ScriptFixtures::EXAMPLE_CHANNEL_ID,
            'language' => 'en-US',
        ]);

        $result = importScript(ScriptFixtures::mutated(function (array $script): array {
            $script['scenes'][0]['character'] = ['pose' => 'g1', 'emotion' => 'E2'];

            return $script;
        }));

        $this->get(ScriptResource::getUrl('view', ['record' => $result->script]))
            ->assertOk()
            ->assertSee('G1 — Aponta com o indicador para uma peça')
            ->assertSee('E2 — Sobrancelha levantada, meio sorriso')
            ->assertSee('Emoção')
            ->assertSee('Expressões e gestos de Cogwick (3)')
            ->assertSee('Atento, olhando o objeto de perto');
    });
});

describe('channel form', function (): void {
    it('hints when the chosen reference character is not ready, without blocking the save', function (): void {
        $channel = Channel::factory()->create();
        $incomplete = Character::factory()->reference()->create(['name' => 'Cogwick']);
        $ready = CharacterFixtures::readyReferenceCharacter();

        expect(ChannelForm::characterHint($incomplete->getKey()))
            ->toBe('O personagem Cogwick ainda não tem folha e cenário aprovados: aprove-os em Personagens antes de produzir.')
            ->and(ChannelForm::characterHint($ready->getKey()))->toBeNull()
            ->and(ChannelForm::characterHint(Character::factory()->create()->getKey()))->toBeNull()
            ->and(ChannelForm::characterHint(null))->toBeNull();

        Livewire::test(EditChannel::class, ['record' => $channel->getRouteKey()])
            ->fillForm(['character_id' => $incomplete->getKey()])
            ->assertSee('ainda não tem folha e cenário aprovados')
            ->call('save')
            ->assertHasNoFormErrors();

        expect($channel->refresh()->character_id)->toBe($incomplete->getKey());
    });
});
