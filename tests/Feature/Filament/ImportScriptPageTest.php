<?php

declare(strict_types=1);

use App\Filament\Pages\ImportScript;
use App\Filament\Resources\Scripts\ScriptResource;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\User;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use Tests\Support\ScriptFixtures;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create());
});

/**
 * Number of scripts and revisions, to prove nothing was persisted.
 *
 * @return array{int, int}
 */
function scriptCounts(): array
{
    return [Script::query()->count(), ScriptRevision::query()->count()];
}

/**
 * Titles of every notification sent so far, in order (`assertNotified()` consumes them all at its first call).
 *
 * @return list<string>
 */
function notifiedTitles(): array
{
    app(NotificationMailbox::class)->flush();

    $notifications = new Notifications;
    $notifications->mount();
    $notifications->pullNotifications();

    return $notifications->notifications
        ->map(fn (Notification $notification): string => (string) $notification->getTitle())
        ->values()
        ->all();
}

/**
 * Asserts that the texts appear in the rendered HTML in this order.
 *
 * @param  list<string>  $texts
 */
function expectInOrder(string $html, array $texts): void
{
    $offset = 0;

    foreach ($texts as $text) {
        $position = mb_strpos($html, e($text), $offset);
        expect($position)->not->toBeFalse("«{$text}» not found after offset {$offset}.");
        $offset = (int) $position + mb_strlen(e($text));
    }
}

it('renders under "Roteiros" and is not available to guests', function (): void {
    expect(ImportScript::getNavigationGroup())->toBe('Roteiros')
        ->and(ImportScript::getNavigationLabel())->toBe('Importar roteiro');

    $this->get(ImportScript::getUrl())
        ->assertOk()
        ->assertSee('Importar roteiro')
        ->assertSee('script_id');

    auth()->logout();

    $this->get(ImportScript::getUrl())->assertRedirect('/admin/login');
});

describe('exactly one input mode', function (): void {
    it('requires a file or a pasted JSON', function (): void {
        $errors = Livewire::test(ImportScript::class)
            ->fillForm(['json' => "  \n "])
            ->call('import')
            ->assertHasFormErrors(['file', 'json'])
            ->errors();

        expect($errors->first('data.json'))->toBe('Envie um arquivo .json ou cole o JSON do roteiro.')
            ->and(scriptCounts())->toBe([0, 0]);
    });

    it('rejects a file and a pasted JSON together', function (): void {
        ScriptFixtures::exampleChannel();

        $errors = Livewire::test(ImportScript::class)
            ->fillForm([
                'file' => UploadedFile::fake()->createWithContent('elevator.v1.json', ScriptFixtures::exampleJson()),
                'json' => ScriptFixtures::exampleJson(),
            ])
            ->call('import')
            ->assertHasFormErrors(['file', 'json'])
            ->errors();

        expect($errors->first('data.file'))->toBe('Use só um modo: remova o arquivo ou apague o texto colado.')
            ->and(scriptCounts())->toBe([0, 0]);
    });

    it('accepts only .json files', function (): void {
        $errors = Livewire::test(ImportScript::class)
            ->fillForm(['file' => UploadedFile::fake()->createWithContent('script.txt', ScriptFixtures::exampleJson())])
            ->call('import')
            ->assertHasFormErrors(['file'])
            ->errors();

        expect($errors->first('data.file'))->toBe('Envie um arquivo .json.')
            ->and(scriptCounts())->toBe([0, 0]);
    });

    it('limits files to 2 MB', function (): void {
        $errors = Livewire::test(ImportScript::class)
            ->fillForm(['file' => UploadedFile::fake()->create('big.json', 2049, 'application/json')])
            ->call('import')
            ->assertHasFormErrors(['file'])
            ->errors();

        expect($errors->first('data.file'))->toBe('O arquivo deve ter no máximo 2 MB.');
    });
});

it('imports the pasted example and redirects to the script page', function (): void {
    ScriptFixtures::exampleChannel();

    $component = Livewire::test(ImportScript::class)
        ->fillForm(['json' => ScriptFixtures::exampleJson()])
        ->call('import')
        ->assertHasNoFormErrors();

    $script = Script::query()->sole();

    $component
        ->assertRedirect(ScriptResource::getUrl('view', ['record' => $script]));

    expect(notifiedTitles())->toBe([
        'Roteiro importado: Why elevators almost never fall — revisão 1',
        // The shortened example is far below its 25:00 target (T05 notes).
        'Importado com 1 aviso(s)',
    ]);

    expect($script->current_revision)->toBe(1)
        ->and($script->latestRevision?->warnings)->toHaveCount(1)
        ->and($script->latestRevision?->warnings[0]['code'])->toBe('duration_mismatch');
});

it('imports the example uploaded as a file and does not keep the upload', function (): void {
    ScriptFixtures::exampleChannel();
    $upload = UploadedFile::fake()->createWithContent('elevator.v1.json', ScriptFixtures::exampleJson());

    $component = Livewire::test(ImportScript::class)
        ->fillForm(['file' => $upload]);

    /** @var list<TemporaryUploadedFile> $temporaryFiles */
    $temporaryFiles = array_values(array_filter(
        (array) $component->get('data.file'),
        fn (mixed $file): bool => $file instanceof TemporaryUploadedFile,
    ));
    expect($temporaryFiles)->toHaveCount(1)
        ->and($temporaryFiles[0]->exists())->toBeTrue();

    $component->call('import')->assertHasNoFormErrors();

    $script = Script::query()->sole();

    $component
        ->assertRedirect(ScriptResource::getUrl('view', ['record' => $script]))
        ->assertNotified('Roteiro importado: Why elevators almost never fall — revisão 1');

    expect($script->title)->toBe('Why elevators almost never fall')
        ->and($temporaryFiles[0]->exists())->toBeFalse();
});

it('shows invalid JSON on the page, saves nothing and keeps the pasted text', function (): void {
    $text = "{\n  \"schema_version\": \"1.0.0\",\n  \"title\": \"Broken\"\n";

    Livewire::test(ImportScript::class)
        ->fillForm(['json' => $text])
        ->call('import')
        ->assertHasNoFormErrors()
        ->assertNoRedirect()
        ->assertNotified('Importação recusada')
        ->assertSet('importErrors.0.code', 'invalid_json')
        ->assertSee('A importação foi recusada: 1 erro(s). Nada foi salvo.')
        ->assertSee('JSON inválido')
        ->assertSee('Origem: texto colado.')
        ->assertSchemaStateSet(['json' => $text], 'form');

    expect(scriptCounts())->toBe([0, 0]);
});

it('groups errors: general first, then each scene, then each short', function (): void {
    ScriptFixtures::exampleChannel();

    $json = ScriptFixtures::mutated(function (array $script): array {
        $script['language'] = 'pt-BR';                          // general (language_mismatch)
        $script['scenes'][3]['visual']['template'] = 'missing'; // s004 (unknown_template)
        $script['shorts'][0]['scene_ids'][] = 's999';           // sh01 (unknown_scene_in_short)

        return $script;
    });

    $component = Livewire::test(ImportScript::class)
        ->fillForm(['json' => $json])
        ->call('import')
        ->assertNoRedirect();

    expect(collect($component->get('importErrors'))->pluck('code')->sort()->values()->all())
        ->toBe(['language_mismatch', 'unknown_scene_in_short', 'unknown_template']);

    expectInOrder($component->html(), [
        'Gerais',
        'Idioma do roteiro (pt-BR) diferente do idioma do canal',
        '/language',
        'Cena s004',
        'Template «missing» não existe',
        '/scenes/3/visual/template',
        'Short sh01',
        'O short usa a cena «s999»',
        '/shorts/0/scene_ids/2',
    ]);

    expect(scriptCounts())->toBe([0, 0]);
});

it('imports with warnings, notifies them and lists them on the script page', function (): void {
    ScriptFixtures::exampleChannel(poses: ['pointing']);

    Livewire::test(ImportScript::class)
        ->fillForm(['json' => ScriptFixtures::exampleJson()])
        ->call('import')
        ->assertHasNoFormErrors()
        ->assertNotified('Importado com 4 aviso(s)');

    $script = Script::query()->sole();

    $this->get(ScriptResource::getUrl('view', ['record' => $script]))
        ->assertOk()
        ->assertSee('Avisos (4)')
        ->assertSeeInOrder([
            'Duração estimada da narração',
            'Cena s003',
            'Pose «explaining» não existe no personagem «Guia»',
            'Cena s004',
            'Pose «thinking»',
            'Cena s006',
            'Pose «waving»',
        ]);
});

it('imports a new revision by paste and the script then has two revisions', function (): void {
    ScriptFixtures::exampleChannel();
    $first = importScript(ScriptFixtures::exampleJson());
    expect($first->ok)->toBeTrue();

    $json = ScriptFixtures::mutated(function (array $script) use ($first): array {
        $script = ['script_id' => $first->script?->getKey(), ...$script];
        $script['revision'] = 2;
        $script['title'] = 'Why elevators (almost) never fall';

        return $script;
    });

    Livewire::test(ImportScript::class)
        ->fillForm(['json' => $json])
        ->call('import')
        ->assertHasNoFormErrors()
        ->assertNotified('Roteiro importado: Why elevators (almost) never fall — revisão 2')
        ->assertRedirect(ScriptResource::getUrl('view', ['record' => $first->script]));

    $script = Script::query()->sole();

    expect($script->current_revision)->toBe(2)
        ->and($script->revisions()->count())->toBe(2);

    $this->get(ScriptResource::getUrl('view', ['record' => $script]))
        ->assertOk()
        ->assertSee('Revisão 2 (atual)');
});
