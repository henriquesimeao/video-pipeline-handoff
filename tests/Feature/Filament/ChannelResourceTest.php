<?php

declare(strict_types=1);

use App\Enums\Renderer;
use App\Filament\Resources\Channels\Pages\CreateChannel;
use App\Filament\Resources\Channels\Pages\EditChannel;
use App\Filament\Resources\Channels\Pages\ListChannels;
use App\Filament\Resources\Channels\Schemas\ChannelForm;
use App\Models\Channel;
use App\Models\Character;
use App\Models\Template;
use App\Models\User;
use App\Models\Voice;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create());
});

/**
 * @return array<string, mixed>
 */
function validChannelForm(array $overrides = []): array
{
    return [
        'name' => 'Science Daily',
        'slug' => 'science-daily',
        'language' => 'en-US',
        'voice_id' => Voice::factory()->create()->getKey(),
        'character_id' => null,
        'default_renderer' => 'hyperframes',
        'budget_long_usd' => '20.00',
        'budget_short_usd' => '1.50',
        'bible' => 'Explains everyday engineering.',
        'style' => '{"colors": {"primary": "#1e40af"}, "logo": null}',
        'youtube_channel_ref' => null,
        ...$overrides,
    ];
}

it('lists channels sorted by name with voice, character and renderer', function (): void {
    $character = Character::factory()->create(['name' => 'Max']);
    $zeta = Channel::factory()->withCharacter($character)->create(['name' => 'Zeta', 'default_renderer' => 'remotion']);
    $alpha = Channel::factory()->create(['name' => 'Alpha']);

    Livewire::test(ListChannels::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$alpha, $zeta], inOrder: true)
        ->assertTableColumnStateSet('character_name', 'Max', $zeta)
        ->assertTableColumnStateSet('character_name', null, $alpha)
        ->assertTableColumnStateSet('voice_name', $alpha->voice->name, $alpha)
        ->assertTableColumnFormattedStateSet('default_renderer', 'Remotion', $zeta)
        ->assertTableColumnFormattedStateSet('budget_long_usd', "US$\u{A0}20,00", $alpha);
});

it('exposes the channel id with a copy button', function (): void {
    $channel = Channel::factory()->create();

    Livewire::test(ListChannels::class)
        ->assertTableColumnStateSet('id', $channel->getKey(), $channel)
        ->assertTableColumnExists('id', fn (TextColumn $column): bool => $column->isCopyable($channel->getKey()), $channel);
});

it('creates a channel', function (): void {
    $character = Character::factory()->create();
    $data = validChannelForm(['character_id' => $character->getKey(), 'default_renderer' => 'remotion']);

    Livewire::test(CreateChannel::class)
        ->fillForm($data)
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect();

    $channel = Channel::query()->sole();

    expect($channel->slug)->toBe('science-daily')
        ->and($channel->voice_id)->toBe($data['voice_id'])
        ->and($channel->character_id)->toBe($character->getKey())
        ->and($channel->default_renderer)->toBe(Renderer::Remotion)
        ->and($channel->budget_short_usd)->toBe('1.50')
        ->and($channel->style)->toBeJsonEquivalentTo([
            'colors' => ['primary' => '#1e40af'],
            'logo' => null,
            'audio' => ['pause_between_scenes_ms' => 300, 'pause_section_change_ms' => 700, 'burn_captions_long' => false],
        ]);
});

it('fills the slug from the name on create', function (): void {
    Livewire::test(CreateChannel::class)
        ->fillForm(['name' => 'Ciência & Engenharia'])
        ->assertSchemaStateSet(['slug' => 'ciencia-engenharia']);
});

it('keeps a slug typed by the user when the name changes', function (): void {
    Livewire::test(CreateChannel::class)
        ->fillForm(['name' => 'First', 'slug' => 'my-own-slug'])
        ->fillForm(['name' => 'Second'])
        ->assertSchemaStateSet(['slug' => 'my-own-slug']);
});

it('does not change the slug when the name is edited', function (): void {
    $channel = Channel::factory()->create(['name' => 'Old', 'slug' => 'old']);

    Livewire::test(EditChannel::class, ['record' => $channel->getRouteKey()])
        ->fillForm(['name' => 'New name'])
        ->assertSchemaStateSet(['slug' => 'old']);
});

it('validates required fields and formats', function (array $data, array $errors): void {
    Livewire::test(CreateChannel::class)
        ->fillForm(validChannelForm($data))
        ->call('create')
        ->assertHasFormErrors($errors);

    expect(Channel::query()->count())->toBe(0);
})->with([
    'name is required' => [['name' => null], ['name' => 'required']],
    'slug is required' => [['slug' => null], ['slug' => 'required']],
    'slug format' => [['slug' => 'Science Daily'], ['slug' => 'regex']],
    'language format' => [['language' => 'en_US'], ['language' => 'regex']],
    'voice is required' => [['voice_id' => null], ['voice_id' => 'required']],
    'renderer in enum' => [['default_renderer' => 'blender'], ['default_renderer' => 'in']],
    'long budget is required' => [['budget_long_usd' => null], ['budget_long_usd' => 'required']],
    'long budget not negative' => [['budget_long_usd' => '-1'], ['budget_long_usd' => 'min']],
    'short budget two decimals' => [['budget_short_usd' => '1.234'], ['budget_short_usd' => 'decimal']],
    'budget fits the column' => [['budget_long_usd' => '1000000'], ['budget_long_usd' => 'max']],
    'bible is required' => [['bible' => null], ['bible' => 'required']],
    'style must be JSON' => [['style' => '{colors: 1}'], ['style']],
    'style must be an object' => [['style' => '[]'], ['style']],
]);

it('rejects a slug taken by another channel', function (): void {
    Channel::factory()->create(['slug' => 'science-daily']);

    $errors = Livewire::test(CreateChannel::class)
        ->fillForm(validChannelForm())
        ->call('create')
        ->assertHasFormErrors(['slug'])
        ->errors();

    expect($errors->first('data.slug'))->toBe('Já existe um canal com este slug.');
});

it('tells the user to restore a soft-deleted channel holding the slug', function (): void {
    Channel::factory()->create(['slug' => 'science-daily'])->delete();

    $errors = Livewire::test(CreateChannel::class)
        ->fillForm(validChannelForm())
        ->call('create')
        ->assertHasFormErrors(['slug'])
        ->errors();

    expect($errors->first('data.slug'))
        ->toBe('Já existe um canal excluído com este slug — restaure-o na lista de excluídos.');
});

describe('voice select (decisions 28 and 39)', function (): void {
    it('offers only voices not used by other channels, soft-deleted channels included', function (): void {
        $free = Voice::factory()->create();
        $usedByActive = Channel::factory()->create()->voice;
        $trashedChannel = Channel::factory()->create();
        $trashedChannel->delete();

        $options = ChannelForm::availableVoiceOptions(null);

        expect(array_keys($options))->toBe([$free->getKey()])
            ->and($options)->not->toHaveKeys([$usedByActive->getKey(), $trashedChannel->voice_id]);
    });

    it('includes the current voice when editing', function (): void {
        $channel = Channel::factory()->create();
        $free = Voice::factory()->create();
        Channel::factory()->create();

        expect(ChannelForm::availableVoiceOptions($channel))
            ->toHaveKeys([$channel->voice_id, $free->getKey()])
            ->toHaveCount(2);
    });

    it('excludes soft-deleted voices', function (): void {
        Voice::factory()->create()->delete();

        expect(ChannelForm::availableVoiceOptions(null))->toBe([]);
    });

    it('shows the available voices in the form', function (): void {
        $free = Voice::factory()->create(['name' => 'Free', 'language' => 'en-US']);
        Channel::factory()->create();

        Livewire::test(CreateChannel::class)
            ->assertFormFieldExists('voice_id', fn ($field): bool => $field->getOptions() === [$free->getKey() => 'Free (en-US)']);
    });

    it('rejects a voice used by another channel with a pt_BR message', function (): void {
        $taken = Channel::factory()->create()->voice;

        $errors = Livewire::test(CreateChannel::class)
            ->fillForm(validChannelForm(['voice_id' => $taken->getKey()]))
            ->call('create')
            ->assertHasFormErrors(['voice_id'])
            ->errors();

        expect($errors->get('data.voice_id'))->toContain('Esta voz já é usada por outro canal.')
            ->and(Channel::query()->count())->toBe(1);
    });

    it('rejects a voice used by a soft-deleted channel and says to restore it', function (): void {
        $trashed = Channel::factory()->create();
        $trashed->delete();

        $errors = Livewire::test(CreateChannel::class)
            ->fillForm(validChannelForm(['voice_id' => $trashed->voice_id]))
            ->call('create')
            ->assertHasFormErrors(['voice_id'])
            ->errors();

        expect($errors->get('data.voice_id'))
            ->toContain('Esta voz é usada por um canal excluído — restaure o canal na lista de excluídos ou escolha outra voz.');
    });

    it('rejects switching to a voice taken by another channel on edit', function (): void {
        $channel = Channel::factory()->create();
        $other = Channel::factory()->create();

        Livewire::test(EditChannel::class, ['record' => $channel->getRouteKey()])
            ->fillForm(['voice_id' => $other->voice_id])
            ->call('save')
            ->assertHasFormErrors(['voice_id']);

        expect($channel->refresh()->voice_id)->not->toBe($other->voice_id);
    });
});

it('edits a channel keeping its voice and empty JSON objects in style', function (): void {
    $channel = Channel::factory()->create(['style' => ['colors' => ['primary' => '#000000']]]);

    Livewire::test(EditChannel::class, ['record' => $channel->getRouteKey()])
        ->assertSchemaStateSet([
            'voice_id' => $channel->voice_id,
            'style' => "{\n    \"colors\": {\n        \"primary\": \"#000000\"\n    }\n}",
        ])
        ->fillForm(['name' => 'Renamed', 'style' => '{"colors": {}, "fonts": {}}'])
        ->call('save')
        ->assertHasNoFormErrors();

    $channel->refresh();

    expect($channel->name)->toBe('Renamed')
        ->and(json_decode($channel->getRawOriginal('style')))->toEqual((object) [
            'colors' => new stdClass,
            'fonts' => new stdClass,
            // The «Áudio» section is always saved into style.audio (T09).
            'audio' => (object) ['pause_between_scenes_ms' => 300, 'pause_section_change_ms' => 700, 'burn_captions_long' => false],
        ]);
});

it('rejects a number out of range in style with a field error (review L1)', function (): void {
    $style = '{"logo": {"scale": 1e400}}';

    $errors = Livewire::test(CreateChannel::class)
        ->fillForm(validChannelForm(['style' => $style]))
        ->call('create')
        ->assertHasFormErrors(['style'])
        ->errors();

    expect($errors->get('data.style'))->toBe(['Número fora do intervalo suportado.'])
        ->and(Channel::query()->count())->toBe(0);

    $channel = Channel::factory()->create()->refresh();
    $before = $channel->getRawOriginal('style');

    Livewire::test(EditChannel::class, ['record' => $channel->getRouteKey()])
        ->fillForm(['style' => $style])
        ->call('save')
        ->assertHasFormErrors(['style']);

    expect($channel->refresh()->getRawOriginal('style'))->toBe($before);
});

it('soft deletes and restores a channel', function (): void {
    $channel = Channel::factory()->create();

    Livewire::test(ListChannels::class)
        ->callAction(TestAction::make('delete')->table($channel));

    expect($channel->refresh()->trashed())->toBeTrue();

    Livewire::test(ListChannels::class)
        ->filterTable('trashed', false)
        ->callAction(TestAction::make('restore')->table($channel));

    expect($channel->refresh()->trashed())->toBeFalse();
});

it('keeps a channel with templates when force deleting it', function (): void {
    $channel = Channel::factory()->create();
    Template::factory()->for($channel)->create();
    $channel->delete();

    Livewire::test(ListChannels::class)
        ->filterTable('trashed', false)
        ->callAction(TestAction::make('forceDelete')->table($channel))
        ->assertNotified('Não foi possível excluir permanentemente');

    expect(Channel::withTrashed()->find($channel->getKey()))->not->toBeNull();
});

it('force deletes an unreferenced channel', function (): void {
    $channel = Channel::factory()->create();
    $channel->delete();

    Livewire::test(ListChannels::class)
        ->filterTable('trashed', false)
        ->callAction(TestAction::make('forceDelete')->table($channel));

    expect(Channel::withTrashed()->find($channel->getKey()))->toBeNull();
});

describe('channel with a soft-deleted voice or character (decision 44)', function (): void {
    it('shows the trashed voice labelled, with a hint, and refuses to save it', function (): void {
        $channel = Channel::factory()->create();
        $voice = $channel->voice;
        $voice->update(['name' => 'Rachel', 'language' => 'en-US']);
        $voice->delete();
        $otherTrashed = Voice::factory()->create();
        $otherTrashed->delete();

        $errors = Livewire::test(EditChannel::class, ['record' => $channel->getRouteKey()])
            ->assertSchemaStateSet(['voice_id' => $voice->getKey()])
            ->assertFormFieldExists('voice_id', fn (Select $field): bool => ($field->getOptions()[$voice->getKey()] ?? null) === 'Rachel (en-US) (excluído)'
                && ! array_key_exists($otherTrashed->getKey(), $field->getOptions())
                && $field->getHint() === ChannelForm::TRASHED_VOICE_HINT)
            ->call('save')
            ->assertHasFormErrors(['voice_id'])
            ->errors();

        expect($errors->first('data.voice_id'))
            ->toBe('A voz deste canal foi excluída — restaure-a em Vozes ou escolha outra voz.');
    });

    it('saves after picking another voice and clears the hint', function (): void {
        $channel = Channel::factory()->create();
        $channel->voice->delete();
        $free = Voice::factory()->create();

        Livewire::test(EditChannel::class, ['record' => $channel->getRouteKey()])
            ->fillForm(['voice_id' => $free->getKey()])
            ->assertFormFieldExists('voice_id', fn (Select $field): bool => $field->getHint() === null)
            ->call('save')
            ->assertHasNoFormErrors();

        expect($channel->refresh()->voice_id)->toBe($free->getKey());
    });

    it('shows no hint for an active voice', function (): void {
        $channel = Channel::factory()->create();

        Livewire::test(EditChannel::class, ['record' => $channel->getRouteKey()])
            ->assertFormFieldExists('voice_id', fn (Select $field): bool => $field->getHint() === null);
    });

    it('offers the trashed voice only to the channel that still points to it', function (): void {
        $channel = Channel::factory()->create();
        $channel->voice->delete();

        expect(ChannelForm::availableVoiceOptions($channel))->toHaveKey($channel->voice_id)
            ->and(ChannelForm::availableVoiceOptions(null))->not->toHaveKey($channel->voice_id)
            ->and(ChannelForm::availableVoiceOptions(Channel::factory()->create()))->not->toHaveKey($channel->voice_id);
    });

    it('shows the voice-taken message instead of the generic one (review L4)', function (): void {
        $taken = Channel::factory()->create()->voice;

        $errors = Livewire::test(CreateChannel::class)
            ->fillForm(validChannelForm(['voice_id' => $taken->getKey()]))
            ->call('create')
            ->assertHasFormErrors(['voice_id'])
            ->errors();

        expect($errors->get('data.voice_id'))->toBe(['Esta voz já é usada por outro canal.']);
    });

    it('still rejects an unknown voice', function (): void {
        Livewire::test(CreateChannel::class)
            ->fillForm(validChannelForm(['voice_id' => '019af3c2-0000-7000-8000-000000000000']))
            ->call('create')
            ->assertHasFormErrors(['voice_id' => 'in']);
    });

    it('shows the trashed character labelled, with a hint, and refuses to save it', function (): void {
        $character = Character::factory()->create(['name' => 'Max']);
        $channel = Channel::factory()->withCharacter($character)->create();
        $character->delete();
        $otherTrashed = Character::factory()->create();
        $otherTrashed->delete();

        $errors = Livewire::test(EditChannel::class, ['record' => $channel->getRouteKey()])
            ->assertSchemaStateSet(['character_id' => $character->getKey()])
            ->assertFormFieldExists('character_id', fn (Select $field): bool => ($field->getOptions()[$character->getKey()] ?? null) === 'Max (excluído)'
                && ! array_key_exists($otherTrashed->getKey(), $field->getOptions())
                && $field->getHint() === ChannelForm::TRASHED_CHARACTER_HINT)
            ->call('save')
            ->assertHasFormErrors(['character_id'])
            ->errors();

        expect($errors->first('data.character_id'))
            ->toBe('O personagem deste canal foi excluído — restaure-o em Personagens, escolha outro ou selecione «Sem personagem».');
    });

    it('saves after picking another character and clears the hint', function (): void {
        $channel = Channel::factory()->withCharacter()->create();
        $channel->character->delete();
        $other = Character::factory()->create();

        Livewire::test(EditChannel::class, ['record' => $channel->getRouteKey()])
            ->assertFormFieldExists('character_id', fn (Select $field): bool => $field->getHint() === ChannelForm::TRASHED_CHARACTER_HINT)
            ->fillForm(['character_id' => $other->getKey()])
            ->assertFormFieldExists('character_id', fn (Select $field): bool => $field->getHint() === null)
            ->call('save')
            ->assertHasNoFormErrors();

        expect($channel->refresh()->character_id)->toBe($other->getKey());
    });

    it('saves with «Sem personagem» when the character was deleted', function (): void {
        $channel = Channel::factory()->withCharacter()->create();
        $channel->character->delete();

        Livewire::test(EditChannel::class, ['record' => $channel->getRouteKey()])
            ->fillForm(['character_id' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($channel->refresh()->character_id)->toBeNull();
    });

    it('lists trashed voice and character labelled', function (): void {
        $voice = Voice::factory()->create(['name' => 'Rachel']);
        $character = Character::factory()->create(['name' => 'Max']);
        $channel = Channel::factory()->for($voice)->withCharacter($character)->create();
        $voice->delete();
        $character->delete();

        Livewire::test(ListChannels::class)
            ->assertTableColumnStateSet('voice_name', 'Rachel (excluído)', $channel)
            ->assertTableColumnStateSet('character_name', 'Max (excluído)', $channel);
    });
});

it('bulk force deletes unreferenced channels and keeps referenced ones', function (): void {
    $withTemplate = Channel::factory()->create();
    Template::factory()->for($withTemplate)->create();
    $unusedA = Channel::factory()->create();
    $unusedB = Channel::factory()->create();
    collect([$withTemplate, $unusedA, $unusedB])->each->delete();

    Livewire::test(ListChannels::class)
        ->filterTable('trashed', false)
        ->selectTableRecords([$withTemplate->getKey(), $unusedA->getKey(), $unusedB->getKey()])
        ->callAction(TestAction::make('forceDelete')->table()->bulk())
        ->assertNotified('2 excluídos permanentemente; 1 mantido porque ainda está em uso (inclusive por registros excluídos).');

    expect(Channel::withTrashed()->whereKey([$unusedA->getKey(), $unusedB->getKey()])->count())->toBe(0)
        ->and(Channel::withTrashed()->find($withTemplate->getKey()))->not->toBeNull();
});

it('bulk force delete says nothing was deleted when every selected channel is referenced', function (): void {
    $channels = Channel::factory()->count(2)->create();
    $channels->each(fn (Channel $channel) => Template::factory()->for($channel)->create());
    $channels->each->delete();

    Livewire::test(ListChannels::class)
        ->filterTable('trashed', false)
        ->selectTableRecords($channels->modelKeys())
        ->callAction(TestAction::make('forceDelete')->table()->bulk())
        ->assertNotified('Nada foi excluído: os 2 registros ainda estão em uso (inclusive por registros excluídos).');

    expect(Channel::withTrashed()->whereKey($channels->modelKeys())->count())->toBe(2);
});

it('bulk force delete reports an unexpected database error and counts it as a failure', function (): void {
    Exceptions::fake();

    $failing = Channel::factory()->create();
    $referenced = Channel::factory()->create();
    Template::factory()->for($referenced)->create();
    $unused = Channel::factory()->create();
    collect([$failing, $referenced, $unused])->each->delete();

    Channel::forceDeleting(function (Channel $channel) use ($failing): void {
        if ($channel->is($failing)) {
            $previous = new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
            $previous->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'];

            throw new QueryException('mysql', 'delete from `channels` where `id` = ?', [$channel->getKey()], $previous);
        }
    });

    Livewire::test(ListChannels::class)
        ->filterTable('trashed', false)
        ->selectTableRecords([$failing->getKey(), $referenced->getKey(), $unused->getKey()])
        ->callAction(TestAction::make('forceDelete')->table()->bulk())
        ->assertHasNoErrors()
        ->assertNotified('1 excluído permanentemente; 1 mantido porque ainda está em uso (inclusive por registros excluídos); 1 não excluído por erro inesperado (detalhes no log).');

    Exceptions::assertReported(fn (QueryException $exception): bool => ($exception->errorInfo[1] ?? null) === 1205);
    Exceptions::assertReportedCount(1);

    expect(Channel::withTrashed()->find($unused->getKey()))->toBeNull()
        ->and(Channel::withTrashed()->whereKey([$failing->getKey(), $referenced->getKey()])->count())->toBe(2);
});
