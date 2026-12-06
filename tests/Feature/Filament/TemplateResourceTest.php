<?php

declare(strict_types=1);

use App\Filament\Resources\Templates\Pages\CreateTemplate;
use App\Filament\Resources\Templates\Pages\EditTemplate;
use App\Filament\Resources\Templates\Pages\ListTemplates;
use App\Filament\Resources\Templates\Schemas\TemplateForm;
use App\Models\Channel;
use App\Models\Template;
use App\Models\User;
use Database\Seeders\TemplateSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Livewire\Livewire;
use Tests\Support\ScriptFixtures;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create());
});

const TIMELINE_PARAMS_SCHEMA = '{"$schema": "https://json-schema.org/draft/2020-12/schema", "type": "object", "properties": {}}';

/**
 * @return array<string, mixed>
 */
function validTemplateForm(array $overrides = []): array
{
    return [
        'channel_id' => null,
        'key' => 'timeline',
        'params_schema' => TIMELINE_PARAMS_SCHEMA,
        ...$overrides,
    ];
}

/**
 * First validation message of a template form field after trying to create the template.
 */
function templateCreateError(array $data, string $field = 'key'): ?string
{
    return Livewire::test(CreateTemplate::class)
        ->fillForm(validTemplateForm($data))
        ->call('create')
        ->assertHasFormErrors([$field])
        ->errors()
        ->first("data.{$field}");
}

it('lists templates with their scope', function (): void {
    $channel = Channel::factory()->create(['name' => 'Science Daily']);
    $global = Template::factory()->create(['key' => 'timeline']);
    $own = Template::factory()->for($channel)->create(['key' => 'timeline']);

    Livewire::test(ListTemplates::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$global, $own])
        ->assertTableColumnStateSet('scope', 'Global', $global)
        ->assertTableColumnStateSet('scope', 'Science Daily', $own);
});

it('filters templates by scope', function (): void {
    $channel = Channel::factory()->create();
    $global = Template::factory()->create();
    $own = Template::factory()->for($channel)->create();
    $other = Template::factory()->for(Channel::factory())->create();

    Livewire::test(ListTemplates::class)
        ->filterTable('scope', 'global')
        ->assertCanSeeTableRecords([$global])
        ->assertCanNotSeeTableRecords([$own, $other])
        ->filterTable('scope', $channel->getKey())
        ->assertCanSeeTableRecords([$own])
        ->assertCanNotSeeTableRecords([$global, $other]);
});

it('creates a global template keeping empty JSON objects', function (): void {
    Livewire::test(CreateTemplate::class)
        ->fillForm(validTemplateForm())
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect();

    $template = Template::query()->sole();

    expect($template->channel_id)->toBeNull()
        ->and($template->key)->toBe('timeline')
        ->and(json_decode($template->getRawOriginal('params_schema'))->properties)->toEqual(new stdClass);
});

it('creates a channel template', function (): void {
    $channel = Channel::factory()->create();

    Livewire::test(CreateTemplate::class)
        ->fillForm(validTemplateForm(['channel_id' => $channel->getKey()]))
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Template::query()->sole()->channel_id)->toBe($channel->getKey());
});

it('validates required fields and formats', function (array $data, array $errors): void {
    Livewire::test(CreateTemplate::class)
        ->fillForm(validTemplateForm($data))
        ->call('create')
        ->assertHasFormErrors($errors);

    expect(Template::query()->count())->toBe(0);
})->with([
    'key is required' => [['key' => null], ['key' => 'required']],
    'key format' => [['key' => 'Time-Line'], ['key' => 'regex']],
    'params schema is required' => [['params_schema' => null], ['params_schema' => 'required']],
    'params schema must be JSON' => [['params_schema' => '{"type": "object"'], ['params_schema']],
    'params schema must be an object' => [['params_schema' => '["object"]'], ['params_schema']],
    'channel must exist' => [['channel_id' => '019af3c2-0000-7000-8000-000000000000'], ['channel_id' => 'in']],
]);

describe('key uniqueness (decision 34)', function (): void {
    it('rejects a second global with the same key', function (): void {
        Template::factory()->create(['key' => 'timeline']);

        expect(templateCreateError([]))->toBe('Já existe um template global com esta chave.');
    });

    it('rejects a second template with the same key in the same channel', function (): void {
        $channel = Channel::factory()->create();
        Template::factory()->for($channel)->create(['key' => 'timeline']);

        expect(templateCreateError(['channel_id' => $channel->getKey()]))
            ->toBe('Este canal já tem um template com esta chave.');
    });

    it('allows the same key in a channel and among globals', function (): void {
        $channel = Channel::factory()->create();
        Template::factory()->create(['key' => 'timeline']);
        Template::factory()->for(Channel::factory())->create(['key' => 'timeline']);

        Livewire::test(CreateTemplate::class)
            ->fillForm(validTemplateForm(['channel_id' => $channel->getKey()]))
            ->call('create')
            ->assertHasNoFormErrors();

        expect(Template::query()->where('key', 'timeline')->count())->toBe(3);
    });

    it('counts a soft-deleted global and tells the user to restore it', function (): void {
        Template::factory()->create(['key' => 'timeline'])->delete();

        expect(templateCreateError([]))
            ->toBe('Já existe um template global excluído com esta chave — restaure-o na lista de excluídos.');
    });

    it('counts a soft-deleted channel template and tells the user to restore it', function (): void {
        $channel = Channel::factory()->create();
        Template::factory()->for($channel)->create(['key' => 'timeline'])->delete();

        expect(templateCreateError(['channel_id' => $channel->getKey()]))
            ->toBe('Este canal já tem um template excluído com esta chave — restaure-o na lista de excluídos.');
    });

    it('rejects changing the key to one taken in the same scope on edit', function (): void {
        Template::factory()->create(['key' => 'timeline']);
        $template = Template::factory()->create(['key' => 'labeled_diagram']);

        Livewire::test(EditTemplate::class, ['record' => $template->getRouteKey()])
            ->fillForm(['key' => 'timeline'])
            ->call('save')
            ->assertHasFormErrors(['key']);

        expect($template->refresh()->key)->toBe('labeled_diagram');
    });

    it('rejects switching a channel template to global when a global has the key', function (): void {
        Template::factory()->create(['key' => 'timeline']);
        $own = Template::factory()->for(Channel::factory())->create(['key' => 'timeline']);

        $errors = Livewire::test(EditTemplate::class, ['record' => $own->getRouteKey()])
            ->fillForm(['channel_id' => null])
            ->call('save')
            ->assertHasFormErrors(['key'])
            ->errors();

        expect($errors->first('data.key'))->toBe('Já existe um template global com esta chave.')
            ->and($own->refresh()->channel_id)->not->toBeNull();
    });

    it('saves a template without changing its key', function (): void {
        $template = Template::factory()->create(['key' => 'timeline']);

        Livewire::test(EditTemplate::class, ['record' => $template->getRouteKey()])
            ->call('save')
            ->assertHasNoFormErrors();
    });

    it('rejects changing the key to one held by a soft-deleted template on edit', function (): void {
        Template::factory()->create(['key' => 'timeline'])->delete();
        $template = Template::factory()->create(['key' => 'labeled_diagram']);

        $errors = Livewire::test(EditTemplate::class, ['record' => $template->getRouteKey()])
            ->fillForm(['key' => 'timeline'])
            ->call('save')
            ->assertHasFormErrors(['key'])
            ->errors();

        expect($errors->first('data.key'))
            ->toBe('Já existe um template global excluído com esta chave — restaure-o na lista de excluídos.')
            ->and($template->refresh()->key)->toBe('labeled_diagram');
    });

    it('rejects changing a channel template key to one held by a soft-deleted template of the channel', function (): void {
        $channel = Channel::factory()->create();
        Template::factory()->for($channel)->create(['key' => 'timeline'])->delete();
        $template = Template::factory()->for($channel)->create(['key' => 'labeled_diagram']);

        $errors = Livewire::test(EditTemplate::class, ['record' => $template->getRouteKey()])
            ->fillForm(['key' => 'timeline'])
            ->call('save')
            ->assertHasFormErrors(['key'])
            ->errors();

        expect($errors->first('data.key'))
            ->toBe('Este canal já tem um template excluído com esta chave — restaure-o na lista de excluídos.');
    });

    it('rejects switching to global when a soft-deleted global has the key', function (): void {
        Template::factory()->create(['key' => 'timeline'])->delete();
        $own = Template::factory()->for(Channel::factory())->create(['key' => 'timeline']);

        $errors = Livewire::test(EditTemplate::class, ['record' => $own->getRouteKey()])
            ->fillForm(['channel_id' => null])
            ->call('save')
            ->assertHasFormErrors(['key'])
            ->errors();

        expect($errors->first('data.key'))
            ->toBe('Já existe um template global excluído com esta chave — restaure-o na lista de excluídos.')
            ->and($own->refresh()->channel_id)->not->toBeNull();
    });
});

describe('template whose channel was soft-deleted (decision 44)', function (): void {
    it('shows the trashed channel labelled, with a hint, and refuses to save it', function (): void {
        $channel = Channel::factory()->create(['name' => 'Old Channel']);
        $template = Template::factory()->for($channel)->create(['key' => 'timeline']);
        $channel->delete();
        $otherTrashed = Channel::factory()->create();
        $otherTrashed->delete();

        $errors = Livewire::test(EditTemplate::class, ['record' => $template->getRouteKey()])
            ->assertSchemaStateSet(['channel_id' => $channel->getKey()])
            ->assertFormFieldExists('channel_id', fn (Select $field): bool => ($field->getOptions()[$channel->getKey()] ?? null) === 'Old Channel (excluído)'
                && ! array_key_exists($otherTrashed->getKey(), $field->getOptions())
                && $field->getHint() === TemplateForm::TRASHED_CHANNEL_HINT)
            ->call('save')
            ->assertHasFormErrors(['channel_id'])
            ->errors();

        expect($errors->first('data.channel_id'))
            ->toBe('O canal deste template foi excluído — restaure-o ou mude o escopo para Global.');
    });

    it('saves after switching to global when no global has the key, clearing the hint', function (): void {
        $channel = Channel::factory()->create();
        $template = Template::factory()->for($channel)->create(['key' => 'timeline']);
        $channel->delete();

        Livewire::test(EditTemplate::class, ['record' => $template->getRouteKey()])
            ->assertFormFieldExists('channel_id', fn (Select $field): bool => $field->getHint() === TemplateForm::TRASHED_CHANNEL_HINT)
            ->fillForm(['channel_id' => null])
            ->assertFormFieldExists('channel_id', fn (Select $field): bool => $field->getHint() === null)
            ->call('save')
            ->assertHasNoFormErrors();

        expect($template->refresh()->channel_id)->toBeNull();
    });

    it('saves after switching to another channel, clearing the hint', function (): void {
        $channel = Channel::factory()->create();
        $template = Template::factory()->for($channel)->create(['key' => 'timeline']);
        $channel->delete();
        $other = Channel::factory()->create();

        Livewire::test(EditTemplate::class, ['record' => $template->getRouteKey()])
            ->assertFormFieldExists('channel_id', fn (Select $field): bool => $field->getHint() === TemplateForm::TRASHED_CHANNEL_HINT)
            ->fillForm(['channel_id' => $other->getKey()])
            ->assertFormFieldExists('channel_id', fn (Select $field): bool => $field->getHint() === null)
            ->call('save')
            ->assertHasNoFormErrors();

        expect($template->refresh()->channel_id)->toBe($other->getKey());
    });

    it('still applies decision 34 when switching to global', function (): void {
        Template::factory()->create(['key' => 'timeline']);
        $channel = Channel::factory()->create();
        $template = Template::factory()->for($channel)->create(['key' => 'timeline']);
        $channel->delete();

        $errors = Livewire::test(EditTemplate::class, ['record' => $template->getRouteKey()])
            ->fillForm(['channel_id' => null])
            ->call('save')
            ->assertHasFormErrors(['key'])
            ->errors();

        expect($errors->first('data.key'))->toBe('Já existe um template global com esta chave.')
            ->and($template->refresh()->channel_id)->toBe($channel->getKey());
    });

    it('does not offer trashed channels on create', function (): void {
        $trashed = Channel::factory()->create();
        $trashed->delete();

        expect(TemplateForm::channelOptions(null))->not->toHaveKey($trashed->getKey());

        Livewire::test(CreateTemplate::class)
            ->fillForm(validTemplateForm(['channel_id' => $trashed->getKey()]))
            ->call('create')
            ->assertHasFormErrors(['channel_id' => 'in']);
    });
});

it('bulk force deletes templates', function (): void {
    $templates = Template::factory()->count(2)->sequence(['key' => 'a_one'], ['key' => 'b_two'])->create();
    $templates->each->delete();

    Livewire::test(ListTemplates::class)
        ->filterTable('trashed', false)
        ->selectTableRecords($templates->modelKeys())
        ->callAction(TestAction::make('forceDelete')->table()->bulk())
        ->assertHasNoErrors();

    expect(Template::withTrashed()->count())->toBe(0);
});

it('edits a template keeping "properties": {}', function (): void {
    $template = Template::factory()->create(['key' => 'timeline']);
    // Stored through the model cast, `{}` would become `[]`: write the raw JSON as an import would.
    $template->forceFill(['params_schema' => json_decode(TIMELINE_PARAMS_SCHEMA)])->save();

    $component = Livewire::test(EditTemplate::class, ['record' => $template->getRouteKey()]);

    expect($component->get('data.params_schema'))->toContain('"properties": {}');

    $component
        ->fillForm(['key' => 'timeline_v2'])
        ->call('save')
        ->assertHasNoFormErrors();

    $template->refresh();

    expect($template->key)->toBe('timeline_v2')
        ->and(json_decode($template->getRawOriginal('params_schema'))->properties)->toEqual(new stdClass);
});

it('soft deletes and restores a template', function (): void {
    $template = Template::factory()->create();

    Livewire::test(ListTemplates::class)
        ->callAction(TestAction::make('delete')->table($template));

    expect($template->refresh()->trashed())->toBeTrue();

    Livewire::test(ListTemplates::class)
        ->filterTable('trashed', false)
        ->callAction(TestAction::make('restore')->table($template));

    expect($template->refresh()->trashed())->toBeFalse();
});

describe('params_schema the importer cannot use (decision 46)', function (): void {
    dataset('unusable params schemas', [
        '$ref to the root' => [
            '{"$ref": "#"}',
            'O schema dos parâmetros não pode ser usado: referência circular: «#» volta a ser aplicado ao mesmo valor sem fim.',
        ],
        'cycle written with %2F' => [
            '{"$defs": {"a/b": {"$ref": "#/$defs/a%2Fb"}}, "$ref": "#/$defs/a%2Fb"}',
            'O schema dos parâmetros não pode ser usado: referência circular: «#/$defs/a~1b» volta a ser aplicado ao mesmo valor sem fim.',
        ],
        'anchor cycle' => [
            '{"$defs": {"n": {"$anchor": "n", "anyOf": [{"type": "string"}, {"$ref": "#n"}]}}, "$ref": "#n"}',
            'O schema dos parâmetros não pode ser usado: referência circular: «#/$defs/n» volta a ser aplicado ao mesmo valor sem fim.',
        ],
        'external $ref' => [
            '{"properties": {"year": {"$ref": "https://example.com/year.json"}}}',
            'O schema dos parâmetros não pode ser usado: a referência «https://example.com/year.json» não é suportada; use apenas referências internas (#, #/… ou #âncora).',
        ],
        '$dynamicRef' => [
            '{"$dynamicAnchor": "node", "properties": {"year": {"$dynamicRef": "#node"}}}',
            'O schema dos parâmetros não pode ser usado: «$dynamicRef» não é suportado em params_schema.',
        ],
        'oversized schema' => [
            (string) json_encode([
                '$defs' => array_combine(
                    array_map(fn (int $i): string => "a{$i}", range(0, 2499)),
                    array_map(fn (int $i): array => ['$ref' => '#/$defs/a'.($i + 1)], range(0, 2499)),
                ),
                '$ref' => '#/$defs/a0',
            ]),
            'O schema dos parâmetros não pode ser usado: o schema é grande demais (mais de 2000 subschemas).',
        ],
        'reference to nothing' => [
            '{"properties": {"year": {"$ref": "#/$defs/missing"}}}',
            'O schema dos parâmetros não pode ser usado: a referência «#/$defs/missing» em «#/properties/year» não aponta para nenhum subschema.',
        ],
        'invalid keyword value at the root' => [
            '{"type": 5}',
            'O schema dos parâmetros não pode ser usado: erro em «#»: ',
        ],
        'invalid keyword value in a subschema' => [
            '{"type": "object", "properties": {"year": {"minLength": -1}}}',
            'O schema dos parâmetros não pode ser usado: erro em «#/properties/year»: ',
        ],
        '$id with a fragment' => [
            '{"properties": {"year": {"$id": "https://example.com/s#year", "type": "string"}}}',
            'O schema dos parâmetros não pode ser usado: «$id» com fragmento («https://example.com/s#year») não é suportado em params_schema; use «$anchor» para nomear um subschema.',
        ],
        'unsupported draft (draft-04)' => [
            '{"$schema": "http://json-schema.org/draft-04/schema#", "type": "object"}',
            'O schema dos parâmetros não pode ser usado: erro em «#»: Unsupported draft-04.',
        ],
    ]);

    it('refuses to create the template', function (string $schema, string $message): void {
        $error = templateCreateError(['params_schema' => $schema], 'params_schema');

        expect($error)->toStartWith($message)
            ->and(Template::query()->count())->toBe(0);
    })->with('unusable params schemas');

    it('refuses to save it on edit', function (string $schema, string $message): void {
        $template = Template::factory()->create(['key' => 'timeline'])->refresh();
        $before = $template->getRawOriginal('params_schema');

        $errors = Livewire::test(EditTemplate::class, ['record' => $template->getRouteKey()])
            ->fillForm(['params_schema' => $schema])
            ->call('save')
            ->assertHasFormErrors(['params_schema'])
            ->errors();

        expect($errors->first('data.params_schema'))->toStartWith($message)
            ->and($template->refresh()->getRawOriginal('params_schema'))->toBe($before);
    })->with('unusable params schemas');

    it('shows only the out-of-range error for a schema with 1e400 (review L1)', function (): void {
        $schema = '{"type": "object", "properties": {"year": {"type": "number", "maximum": 1e400}}}';

        $errors = Livewire::test(CreateTemplate::class)
            ->fillForm(validTemplateForm(['params_schema' => $schema]))
            ->call('create')
            ->assertHasFormErrors(['params_schema'])
            ->errors();

        expect($errors->get('data.params_schema'))->toBe(['Número fora do intervalo suportado.'])
            ->and(Template::query()->count())->toBe(0);

        $template = Template::factory()->create(['key' => 'timeline'])->refresh();
        $before = $template->getRawOriginal('params_schema');

        Livewire::test(EditTemplate::class, ['record' => $template->getRouteKey()])
            ->fillForm(['params_schema' => $schema])
            ->call('save')
            ->assertHasFormErrors(['params_schema']);

        expect($template->refresh()->getRawOriginal('params_schema'))->toBe($before);
    });

    it('shows only the JSON error for text that is not a JSON object', function (): void {
        $errors = Livewire::test(CreateTemplate::class)
            ->fillForm(validTemplateForm(['params_schema' => '{"$ref": "#"']))
            ->call('create')
            ->assertHasFormErrors(['params_schema'])
            ->errors();

        expect($errors->get('data.params_schema'))->toHaveCount(1)
            ->and($errors->first('data.params_schema'))->toContain('deve conter um JSON válido');
    });

    it('saves the seeded templates unchanged', function (): void {
        (new TemplateSeeder)->run();

        foreach (Template::query()->whereIn('key', ['timeline', 'labeled_diagram', 'lottie', 'generated_animation'])->get() as $template) {
            Livewire::test(EditTemplate::class, ['record' => $template->getRouteKey()])
                ->call('save')
                ->assertHasNoFormErrors();
        }

        expect(Template::query()->count())->toBe(4);
    });

    it('creates a template with a recursive tree schema', function (): void {
        $tree = '{"$schema": "https://json-schema.org/draft/2020-12/schema", "$ref": "#/$defs/node", "$defs": {"node": {
            "type": "object", "required": ["label"], "properties": {"label": {"type": "string"},
            "children": {"type": "array", "items": {"$ref": "#/$defs/node"}}}}}}';

        Livewire::test(CreateTemplate::class)
            ->fillForm(validTemplateForm(['params_schema' => $tree]))
            ->call('create')
            ->assertHasNoFormErrors();

        expect(Template::query()->sole()->key)->toBe('timeline');
    });

    it('is still reported by the importer when written to the database directly', function (): void {
        $channel = ScriptFixtures::exampleChannel();
        Template::factory()->for($channel)->create(['key' => 'timeline', 'params_schema' => json_decode('{"$ref": "#"}')]);

        $result = importScript(ScriptFixtures::exampleJson());

        expect(issueCodes($result))->toBe(['invalid_template_schema'])
            ->and($result->errors[0]->sceneId)->toBe('s002');
    });
});
