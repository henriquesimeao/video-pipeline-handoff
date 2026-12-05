<?php

declare(strict_types=1);

use App\Filament\Resources\Characters\Pages\CreateCharacter;
use App\Filament\Resources\Characters\Pages\EditCharacter;
use App\Filament\Resources\Characters\Pages\ListCharacters;
use App\Models\Channel;
use App\Models\Character;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create());
});

/**
 * @return array<string, mixed>
 */
function validCharacterForm(array $overrides = []): array
{
    return [
        'name' => 'Max',
        'bible' => 'Curious engineer who explains things with diagrams.',
        'sprite_disk' => 'local',
        'sprite_path' => 'characters/max',
        'poses' => [
            'poses' => ['neutral', 'pointing'],
            'mouths' => Character::RHUBARB_MOUTHS,
        ],
        ...$overrides,
    ];
}

it('lists characters with pose count and channels', function (): void {
    $character = Character::factory()->withPoses(['neutral', 'pointing', 'waving'])->create();
    Channel::factory()->withCharacter($character)->create(['name' => 'Science Daily']);

    Livewire::test(ListCharacters::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$character])
        ->assertTableColumnStateSet('poses_count', 3, $character)
        ->assertTableColumnStateSet('channels_in_use', ['Science Daily'], $character);
});

it('lists soft-deleted channels using the character, labelled', function (): void {
    $character = Character::factory()->create();
    Channel::factory()->withCharacter($character)->create(['name' => 'Active']);
    Channel::factory()->withCharacter($character)->create(['name' => 'Old'])->delete();

    Livewire::test(ListCharacters::class)
        ->assertTableColumnStateSet('channels_in_use', ['Active', 'Old (excluído)'], $character);
});

it('creates a character with poses and mouths mapped to the poses JSON', function (): void {
    Livewire::test(CreateCharacter::class)
        ->fillForm(validCharacterForm([
            'poses' => ['poses' => ['neutral', 'thinking'], 'mouths' => ['X', 'B', 'A']],
        ]))
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect();

    expect(Character::query()->sole()->poses)->toBe([
        'poses' => ['neutral', 'thinking'],
        'mouths' => ['A', 'B', 'X'],
    ]);
});

it('checks all mouths by default', function (): void {
    Livewire::test(CreateCharacter::class)
        ->assertSchemaStateSet(['poses.mouths' => Character::RHUBARB_MOUTHS]);
});

it('validates required fields and formats', function (array $data, array $errors): void {
    Livewire::test(CreateCharacter::class)
        ->fillForm(validCharacterForm($data))
        ->call('create')
        ->assertHasFormErrors($errors);

    expect(Character::query()->count())->toBe(0);
})->with([
    'name is required' => [['name' => null], ['name' => 'required']],
    'bible is required' => [['bible' => null], ['bible' => 'required']],
    'sprite path is required' => [['sprite_path' => null], ['sprite_path' => 'required']],
    'sprite disk must be configured' => [['sprite_disk' => 'nowhere'], ['sprite_disk' => 'in']],
    'at least one pose' => [['poses' => ['poses' => [], 'mouths' => ['A']]], ['poses.poses' => 'required']],
    'pose format' => [['poses' => ['poses' => ['Pointing Up'], 'mouths' => ['A']]], ['poses.poses.0' => 'regex']],
    'at least one mouth' => [['poses' => ['poses' => ['neutral'], 'mouths' => []]], ['poses.mouths' => 'required']],
    'mouths are Rhubarb shapes' => [['poses' => ['poses' => ['neutral'], 'mouths' => ['Z']]], ['poses.mouths.0' => 'in']],
]);

it('explains the pose format in pt_BR', function (): void {
    $errors = Livewire::test(CreateCharacter::class)
        ->fillForm(validCharacterForm(['poses' => ['poses' => ['Pointing Up'], 'mouths' => ['A']]]))
        ->call('create')
        ->errors();

    expect($errors->first('data.poses.poses.0'))->toBe('Cada pose deve ter só letras minúsculas, números e _.');
});

it('edits a character', function (): void {
    $character = Character::factory()->withPoses(['neutral'])->create();

    Livewire::test(EditCharacter::class, ['record' => $character->getRouteKey()])
        ->assertSchemaStateSet(['poses.poses' => ['neutral']])
        ->fillForm(['name' => 'Renamed', 'poses' => ['poses' => ['neutral', 'waving'], 'mouths' => ['A', 'X']]])
        ->call('save')
        ->assertHasNoFormErrors();

    $character->refresh();

    expect($character->name)->toBe('Renamed')
        ->and($character->poses)->toBe(['poses' => ['neutral', 'waving'], 'mouths' => ['A', 'X']]);
});

it('soft deletes and restores a character', function (): void {
    $character = Character::factory()->create();

    Livewire::test(ListCharacters::class)
        ->callAction(TestAction::make('delete')->table($character));

    expect($character->refresh()->trashed())->toBeTrue();

    Livewire::test(ListCharacters::class)
        ->filterTable('trashed', false)
        ->callAction(TestAction::make('restore')->table($character));

    expect($character->refresh()->trashed())->toBeFalse();
});

it('keeps a character used by a channel when force deleting it', function (): void {
    $character = Character::factory()->create();
    Channel::factory()->withCharacter($character)->create();
    $character->delete();

    Livewire::test(ListCharacters::class)
        ->filterTable('trashed', false)
        ->callAction(TestAction::make('forceDelete')->table($character))
        ->assertNotified('Não foi possível excluir permanentemente');

    expect(Character::withTrashed()->find($character->getKey()))->not->toBeNull();
});

it('keeps a character used only by a soft-deleted channel when force deleting it', function (): void {
    $character = Character::factory()->create();
    Channel::factory()->withCharacter($character)->create()->delete();
    $character->delete();

    Livewire::test(ListCharacters::class)
        ->filterTable('trashed', false)
        ->callAction(TestAction::make('forceDelete')->table($character))
        ->assertNotified('Não foi possível excluir permanentemente');

    expect(Character::withTrashed()->find($character->getKey()))->not->toBeNull();
});

it('bulk force deletes unreferenced characters and keeps referenced ones', function (): void {
    $usedByActive = Character::factory()->create();
    $usedByTrashed = Character::factory()->create();
    $unused = Character::factory()->create();
    Channel::factory()->withCharacter($usedByActive)->create();
    Channel::factory()->withCharacter($usedByTrashed)->create()->delete();
    collect([$usedByActive, $usedByTrashed, $unused])->each->delete();

    Livewire::test(ListCharacters::class)
        ->filterTable('trashed', false)
        ->selectTableRecords([$usedByActive->getKey(), $usedByTrashed->getKey(), $unused->getKey()])
        ->callAction(TestAction::make('forceDelete')->table()->bulk())
        ->assertNotified('1 excluído permanentemente; 2 mantidos porque ainda estão em uso (inclusive por registros excluídos).');

    expect(Character::withTrashed()->find($unused->getKey()))->toBeNull()
        ->and(Character::withTrashed()->find($usedByActive->getKey()))->not->toBeNull()
        ->and(Character::withTrashed()->find($usedByTrashed->getKey()))->not->toBeNull();
});
