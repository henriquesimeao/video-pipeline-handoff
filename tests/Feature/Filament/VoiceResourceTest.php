<?php

declare(strict_types=1);

use App\Filament\Resources\Voices\Pages\CreateVoice;
use App\Filament\Resources\Voices\Pages\EditVoice;
use App\Filament\Resources\Voices\Pages\ListVoices;
use App\Models\Channel;
use App\Models\User;
use App\Models\Voice;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create());
});

/**
 * @return array<string, mixed>
 */
function validVoiceForm(array $overrides = []): array
{
    return [
        'name' => 'Rachel',
        'provider' => 'elevenlabs',
        'provider_voice_id' => '21m00Tcm4TlvDq8ikWAM',
        'model_id' => 'eleven_multilingual_v2',
        'language' => 'en-US',
        'pronunciation_dict' => null,
        'settings' => '{"stability": 0.5, "similarity_boost": 0.75}',
        ...$overrides,
    ];
}

it('lists voices with the channel using them', function (): void {
    $channel = Channel::factory()->create(['name' => 'Science Daily']);
    $free = Voice::factory()->create();

    Livewire::test(ListVoices::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$channel->voice, $free])
        ->assertTableColumnStateSet('channel_in_use', 'Science Daily', $channel->voice)
        ->assertTableColumnStateSet('channel_in_use', null, $free);
});

it('marks the channel using the voice when that channel is soft-deleted', function (): void {
    $channel = Channel::factory()->create(['name' => 'Old Channel']);
    $channel->delete();

    Livewire::test(ListVoices::class)
        ->assertTableColumnStateSet('channel_in_use', 'Old Channel (excluído)', $channel->voice);
});

it('searches voices by name and provider voice id', function (): void {
    $rachel = Voice::factory()->create(['name' => 'Rachel', 'provider_voice_id' => 'abc123']);
    $adam = Voice::factory()->create(['name' => 'Adam', 'provider_voice_id' => 'xyz789']);

    Livewire::test(ListVoices::class)
        ->searchTable('Rachel')
        ->assertCanSeeTableRecords([$rachel])
        ->assertCanNotSeeTableRecords([$adam])
        ->searchTable('xyz789')
        ->assertCanSeeTableRecords([$adam])
        ->assertCanNotSeeTableRecords([$rachel]);
});

it('creates a voice', function (): void {
    Livewire::test(CreateVoice::class)
        ->fillForm(validVoiceForm())
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect();

    $voice = Voice::query()->sole();

    expect($voice->name)->toBe('Rachel')
        ->and($voice->provider_voice_id)->toBe('21m00Tcm4TlvDq8ikWAM')
        ->and($voice->settings)->toBeJsonEquivalentTo(['stability' => 0.5, 'similarity_boost' => 0.75]);
});

it('validates required fields and formats', function (array $data, array $errors): void {
    Livewire::test(CreateVoice::class)
        ->fillForm(validVoiceForm($data))
        ->call('create')
        ->assertHasFormErrors($errors);

    expect(Voice::query()->count())->toBe(0);
})->with([
    'name is required' => [['name' => null], ['name' => 'required']],
    'provider voice id is required' => [['provider_voice_id' => null], ['provider_voice_id' => 'required']],
    'model id is required' => [['model_id' => null], ['model_id' => 'required']],
    'language is required' => [['language' => null], ['language' => 'required']],
    'language must be BCP 47' => [['language' => 'english'], ['language' => 'regex']],
    'language region must be upper case' => [['language' => 'en-us'], ['language' => 'regex']],
    'provider must be elevenlabs' => [['provider' => 'openai'], ['provider' => 'in']],
    'settings are required' => [['settings' => null], ['settings' => 'required']],
]);

it('shows a pt_BR error for invalid JSON in settings', function (): void {
    $errors = Livewire::test(CreateVoice::class)
        ->fillForm(validVoiceForm(['settings' => '{"stability": 0.5,']))
        ->call('create')
        ->assertHasFormErrors(['settings'])
        ->errors();

    expect($errors->first('data.settings'))->toBe('O campo configurações da voz (JSON) deve conter um JSON válido.');
});

it('explains that settings must be a JSON object', function (): void {
    $errors = Livewire::test(CreateVoice::class)
        ->fillForm(validVoiceForm(['settings' => '[]']))
        ->call('create')
        ->errors();

    expect($errors->first('data.settings'))->toContain('deve ser um objeto JSON');
});

it('rejects settings that are not a JSON object', function (string $settings): void {
    Livewire::test(CreateVoice::class)
        ->fillForm(validVoiceForm(['settings' => $settings]))
        ->call('create')
        ->assertHasFormErrors(['settings']);
})->with(['list' => '[1, 2]', 'scalar' => '"text"', 'null' => 'null']);

it('rejects a number out of range in settings with a field error (review L1)', function (string $settings): void {
    $errors = Livewire::test(CreateVoice::class)
        ->fillForm(validVoiceForm(['settings' => $settings]))
        ->call('create')
        ->assertHasFormErrors(['settings'])
        ->errors();

    expect($errors->get('data.settings'))->toBe(['Número fora do intervalo suportado.'])
        ->and(Voice::query()->count())->toBe(0);

    $voice = Voice::factory()->create()->refresh();
    $before = $voice->getRawOriginal('settings');

    Livewire::test(EditVoice::class, ['record' => $voice->getRouteKey()])
        ->fillForm(['settings' => $settings])
        ->call('save')
        ->assertHasFormErrors(['settings']);

    expect($voice->refresh()->getRawOriginal('settings'))->toBe($before);
})->with(['positive' => '{"stability": 1e400}', 'negative, nested in a list' => '{"curve": [0.5, -1e400]}']);

it('edits a voice and keeps empty JSON objects', function (): void {
    $voice = Voice::factory()->create(['settings' => ['stability' => 0.5]]);

    Livewire::test(EditVoice::class, ['record' => $voice->getRouteKey()])
        ->assertSchemaStateSet(['settings' => "{\n    \"stability\": 0.5\n}"])
        ->fillForm(['name' => 'Renamed', 'settings' => '{"stability": 0.4, "extra": {}}'])
        ->call('save')
        ->assertHasNoFormErrors();

    $voice->refresh();

    expect($voice->name)->toBe('Renamed')
        ->and(json_decode($voice->getRawOriginal('settings')))->toEqual((object) ['stability' => 0.4, 'extra' => new stdClass]);
});

it('soft deletes and restores a voice', function (): void {
    $voice = Voice::factory()->create();

    Livewire::test(ListVoices::class)
        ->callAction(TestAction::make('delete')->table($voice));

    expect($voice->refresh()->trashed())->toBeTrue();

    Livewire::test(ListVoices::class)
        ->filterTable('trashed', false)
        ->assertCanSeeTableRecords([$voice])
        ->callAction(TestAction::make('restore')->table($voice));

    expect($voice->refresh()->trashed())->toBeFalse();
});

it('force deletes an unused voice', function (): void {
    $voice = Voice::factory()->create();
    $voice->delete();

    Livewire::test(ListVoices::class)
        ->filterTable('trashed', false)
        ->callAction(TestAction::make('forceDelete')->table($voice));

    expect(Voice::withTrashed()->find($voice->getKey()))->toBeNull();
});

it('keeps a voice used by a channel when force deleting it and shows a notification', function (): void {
    $channel = Channel::factory()->create();
    $voice = $channel->voice;
    $voice->delete();

    Livewire::test(ListVoices::class)
        ->filterTable('trashed', false)
        ->callAction(TestAction::make('forceDelete')->table($voice))
        ->assertNotified('Não foi possível excluir permanentemente');

    expect(Voice::withTrashed()->find($voice->getKey()))->not->toBeNull();
});

it('keeps a voice used by a channel when force deleting it from the edit page', function (): void {
    $channel = Channel::factory()->create();
    $voice = $channel->voice;
    $voice->delete();

    Livewire::test(EditVoice::class, ['record' => $voice->getRouteKey()])
        ->callAction('forceDelete')
        ->assertNotified('Não foi possível excluir permanentemente')
        ->assertNoRedirect();

    expect(Voice::withTrashed()->find($voice->getKey()))->not->toBeNull();
});

it('bulk force deletes unused voices and keeps those used by channels, deleted ones included', function (): void {
    $usedByActive = Channel::factory()->create()->voice;
    $trashedChannel = Channel::factory()->create();
    $trashedChannel->delete();
    $usedByTrashed = $trashedChannel->voice;
    $unused = Voice::factory()->create();
    collect([$usedByActive, $usedByTrashed, $unused])->each->delete();

    Livewire::test(ListVoices::class)
        ->filterTable('trashed', false)
        ->selectTableRecords([$usedByActive->getKey(), $usedByTrashed->getKey(), $unused->getKey()])
        ->callAction(TestAction::make('forceDelete')->table()->bulk())
        ->assertNotified('1 excluído permanentemente; 2 mantidos porque ainda estão em uso (inclusive por registros excluídos).');

    expect(Voice::withTrashed()->find($unused->getKey()))->toBeNull()
        ->and(Voice::withTrashed()->whereKey([$usedByActive->getKey(), $usedByTrashed->getKey()])->count())->toBe(2);
});

it('bulk force deletes when every selected voice is unused', function (): void {
    $voices = Voice::factory()->count(2)->create();
    $voices->each->delete();

    Livewire::test(ListVoices::class)
        ->filterTable('trashed', false)
        ->selectTableRecords($voices->modelKeys())
        ->callAction(TestAction::make('forceDelete')->table()->bulk())
        ->assertNotified('Excluído');

    expect(Voice::withTrashed()->count())->toBe(0);
});
