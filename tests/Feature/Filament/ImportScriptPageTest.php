<?php

declare(strict_types=1);

use App\Domain\Scripts\ImportIssue;
use App\Domain\Scripts\ScriptChecksum;
use App\Filament\Pages\ImportScript;
use App\Filament\Resources\Scripts\ScriptResource;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\User;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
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
 * Every notification sent so far, in order (`assertNotified()` consumes them all at its first call).
 *
 * @return list<Notification>
 */
function sentNotifications(): array
{
    app(NotificationMailbox::class)->flush();

    $notifications = new Notifications;
    $notifications->mount();
    $notifications->pullNotifications();

    return $notifications->notifications->values()->all();
}

/**
 * Titles of every notification sent so far, in order.
 *
 * @return list<string>
 */
function notifiedTitles(): array
{
    return array_map(fn (Notification $notification): string => (string) $notification->getTitle(), sentNotifications());
}

/**
 * Temporary Livewire uploads currently held by the file field.
 *
 * @return list<TemporaryUploadedFile>
 */
function temporaryUploads(Testable $component): array
{
    return array_values(array_filter(
        (array) $component->get('data.file'),
        fn (mixed $file): bool => $file instanceof TemporaryUploadedFile,
    ));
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

/**
 * A pt-BR script pretty-printed as the Claude skill writes it (unescaped unicode and slashes), with as many scenes as
 * fit in {@see ImportScript::MAX_PASTE_CHARACTERS}. Each scene has an unknown property, so the import is refused with
 * more than {@see ImportScript::MAX_SHOWN_ERRORS} errors.
 */
function accentedScriptAtPasteLimit(): string
{
    $script = ScriptFixtures::example();
    $script['language'] = 'pt-BR';
    $script['title'] = 'Por que os elevadores quase nunca caem: física, freios e segurança';

    // Denser in accents than usual pt-BR prose, to leave a margin.
    $narration = 'Ação, reação, função, pressão e tensão: é física. Às vezes há frenagem automática; não é mágica, '
        .'é engenharia de segurança. Até o cabo mais grosso tem redundância — três, às vezes até oito cabos.';
    $scene = [...$script['scenes'][4], 'narration' => $narration, 'section' => 'Mecânica e segurança', 'bogus' => true];

    $encode = static fn (array $payload): string => json_encode(
        $payload,
        JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    );

    $script['scenes'] = [];
    $text = $encode($script);

    for ($i = 1; $i <= 999; $i++) {
        $script['scenes'][] = [...$scene, 'scene_id' => sprintf('s%03d', $i)];
        $candidate = $encode($script);

        if (mb_strlen($candidate) > ImportScript::MAX_PASTE_CHARACTERS) {
            break;
        }

        $text = $candidate;
    }

    return $text;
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

    it('rejects a file and a pasted JSON together and discards the upload', function (): void {
        ScriptFixtures::exampleChannel();

        $component = Livewire::test(ImportScript::class)
            ->fillForm([
                'file' => UploadedFile::fake()->createWithContent('elevator.v1.json', ScriptFixtures::exampleJson()),
                'json' => ScriptFixtures::exampleJson(),
            ]);
        $uploads = temporaryUploads($component);
        expect($uploads)->toHaveCount(1)->and($uploads[0]->exists())->toBeTrue();

        $errors = $component
            ->call('import')
            ->assertHasFormErrors(['file', 'json'])
            ->errors();

        expect($errors->first('data.file'))->toBe('Use só um modo: arquivo ou texto colado. O arquivo foi descartado; envie-o de novo se for usá-lo.')
            ->and($errors->first('data.json'))->toBe('Use só um modo: arquivo ou texto colado. Apague o texto para importar pelo arquivo.')
            ->and($uploads[0]->exists())->toBeFalse()
            ->and(temporaryUploads($component))->toBe([])
            ->and($component->get('data.json'))->toBe(ScriptFixtures::exampleJson())
            ->and(scriptCounts())->toBe([0, 0]);
    });

    it('accepts only .json files and discards a rejected upload', function (): void {
        $component = Livewire::test(ImportScript::class)
            ->fillForm(['file' => UploadedFile::fake()->createWithContent('script.txt', ScriptFixtures::exampleJson())]);
        $uploads = temporaryUploads($component);
        expect($uploads)->toHaveCount(1)->and($uploads[0]->exists())->toBeTrue();

        $errors = $component
            ->call('import')
            ->assertHasFormErrors(['file'])
            ->errors();

        expect($errors->first('data.file'))->toBe('Envie um arquivo .json.')
            ->and($uploads[0]->exists())->toBeFalse()
            ->and(temporaryUploads($component))->toBe([])
            ->and(scriptCounts())->toBe([0, 0]);
    });

    it('rejects a binary file named .json by its MIME type', function (): void {
        // In tests Livewire reports the faked MIME type; in production it is detected from the contents.
        $binary = UploadedFile::fake()
            ->createWithContent('elevator.json', "\x89PNG\r\n\x1a\n".random_bytes(64))
            ->mimeType('image/png');

        $component = Livewire::test(ImportScript::class)->fillForm(['file' => $binary]);
        $uploads = temporaryUploads($component);

        $errors = $component
            ->call('import')
            ->assertHasFormErrors(['file'])
            ->errors();

        expect($errors->first('data.file'))->toBe('Envie um arquivo .json.')
            ->and($uploads[0]->exists())->toBeFalse()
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

    it('limits pasted text to 150 KB, in the browser and on the server', function (): void {
        $component = Livewire::test(ImportScript::class)
            ->assertFormFieldExists('json', fn (Textarea $field): bool => $field->getMaxLength() === 150_000);

        expect(ImportScript::MAX_PASTE_CHARACTERS)->toBe(150_000)
            ->and($component->html())->toContain('maxlength="150000"');

        $errors = $component
            ->fillForm(['json' => '"'.str_repeat('a', ImportScript::MAX_PASTE_CHARACTERS - 1).'"'])
            ->call('import')
            ->assertHasFormErrors(['json'])
            ->errors();

        expect($errors->first('data.json'))->toBe('Texto grande demais para colar (máx. 150 KB): use o envio de arquivo.')
            ->and($component->get('importErrors'))->toBe([])
            ->and(scriptCounts())->toBe([0, 0]);

        // At the limit the text reaches the importer (here: a JSON string, not an object).
        $component
            ->fillForm(['json' => '"'.str_repeat('a', ImportScript::MAX_PASTE_CHARACTERS - 2).'"'])
            ->call('import')
            ->assertHasNoFormErrors()
            ->assertSet('importErrors.0.code', 'root_not_object');
    });

    it('keeps the second attempt of an accented paste at the limit under Livewire\'s max_size', function (): void {
        $text = accentedScriptAtPasteLimit();

        $nonAscii = preg_match_all('/[^\x00-\x7F]/u', $text);
        expect(mb_strlen($text))->toBeLessThanOrEqual(ImportScript::MAX_PASTE_CHARACTERS)
            ->and(mb_strlen($text))->toBeGreaterThan(ImportScript::MAX_PASTE_CHARACTERS - 2_000)
            ->and($nonAscii / mb_strlen($text))->toBeGreaterThan(0.04);

        // First attempt: refused (no channel, one unknown property per scene), so the snapshot now carries the text and
        // the first 200 errors.
        $component = Livewire::test(ImportScript::class)
            ->fillForm(['json' => $text])
            ->call('import')
            ->assertHasNoFormErrors()
            ->assertCount('importErrors', ImportScript::MAX_SHOWN_ERRORS);

        // Second attempt, worst case: the user edited the text, so the request carries the old text in the snapshot
        // (encoded by the server with `json_encode` defaults: `é` → `\u00e9`) and the new one in `updates`, all
        // serialized again by the browser's `JSON.stringify` (no unicode or slash escaping), as livewire.js does.
        $edited = mb_substr($text, 0, -1).' ';
        $body = json_encode([
            '_token' => str_repeat('x', 40),
            'components' => [[
                'snapshot' => json_encode($component->snapshot, JSON_THROW_ON_ERROR),
                'updates' => ['data.json' => $edited],
                'calls' => [['path' => '', 'method' => 'import', 'params' => []]],
            ]],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $maxSize = config('livewire.payload.max_size');

        expect($maxSize)->toBe(1024 * 1024)
            ->and(strlen($body))->toBeLessThan($maxSize);
    });

    it('answers a request over Livewire\'s max_size with 413 and a pt_BR message', function (): void {
        $message = 'A requisição ficou grande demais. Para roteiros grandes, use o envio de arquivo.';
        $body = json_encode(['components' => [[
            'snapshot' => str_repeat('x', (int) config('livewire.payload.max_size')),
            'updates' => [],
            'calls' => [],
        ]]], JSON_THROW_ON_ERROR);
        $update = fn (array $headers = []): TestResponse => $this->call(
            'POST',
            app(HandleRequests::class)->getUpdateUri(),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_LIVEWIRE' => '1', ...$headers],
            content: $body,
        );

        // What livewire.js sends (no JSON `Accept`): plain text, shown in Livewire's error modal.
        $update()
            ->assertStatus(413)
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertContent($message);

        $update(['HTTP_ACCEPT' => 'application/json'])
            ->assertStatus(413)
            ->assertExactJson(['message' => $message]);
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

    $temporaryFiles = temporaryUploads($component);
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

it('imports a file saved with a UTF-8 byte order mark', function (): void {
    ScriptFixtures::exampleChannel();

    $component = Livewire::test(ImportScript::class)
        ->fillForm(['file' => UploadedFile::fake()->createWithContent('elevator.v1.json', "\u{FEFF}".ScriptFixtures::exampleJson())]);
    $uploads = temporaryUploads($component);

    $component->call('import')->assertHasNoFormErrors();

    $script = Script::query()->sole();

    $component->assertRedirect(ScriptResource::getUrl('view', ['record' => $script]));

    expect($script->latestRevision?->checksum)->toBe(ScriptChecksum::forJson(ScriptFixtures::exampleJson()))
        ->and($uploads[0]->exists())->toBeFalse();
});

it('discards the upload when the import is refused', function (): void {
    // No channel: the importer returns channel_not_found.
    $component = Livewire::test(ImportScript::class)
        ->fillForm(['file' => UploadedFile::fake()->createWithContent('elevator.v1.json', ScriptFixtures::exampleJson())]);
    $uploads = temporaryUploads($component);

    $component
        ->call('import')
        ->assertHasNoFormErrors()
        ->assertSet('importErrors.0.code', 'channel_not_found')
        ->assertSee('Origem: arquivo elevator.v1.json.');

    expect($uploads[0]->exists())->toBeFalse()
        ->and(temporaryUploads($component))->toBe([])
        ->and(scriptCounts())->toBe([0, 0]);
});

it('keeps only the first 200 errors and shows how many more there are', function (): void {
    ScriptFixtures::exampleChannel();

    // 250 scenes with an unknown property: one schema error each.
    $json = ScriptFixtures::mutated(function (array $script): array {
        $scene = $script['scenes'][4];
        $script['scenes'] = [];
        for ($i = 1; $i <= 250; $i++) {
            $script['scenes'][] = [...$scene, 'scene_id' => sprintf('s%03d', $i), 'bogus' => true];
        }

        return $script;
    });

    $component = Livewire::test(ImportScript::class)
        ->fillForm(['json' => $json])
        ->call('import')
        ->assertNoRedirect()
        ->assertSet('importErrorTotal', 250)
        ->assertCount('importErrors', ImportScript::MAX_SHOWN_ERRORS)
        ->assertSee('A importação foi recusada: 250 erro(s). Nada foi salvo.')
        ->assertSee('Cena s200')
        ->assertDontSee('Cena s201')
        ->assertSee('… e mais 50 erros.');

    expect(collect($component->get('importErrors'))->pluck('code')->unique()->all())->toBe(['schema_additional_properties']);
});

it('escapes the script title and the warnings in the notifications, one warning per line', function (): void {
    ScriptFixtures::exampleChannel(poses: ['pointing']);

    $json = ScriptFixtures::mutated(function (array $script): array {
        $script['title'] = '<img src=x onerror=alert(1)> elevators';
        $script['scenes'][2]['character']['pose'] = '<script>alert(2)</script>';

        return $script;
    });

    Livewire::test(ImportScript::class)
        ->fillForm(['json' => $json])
        ->call('import')
        ->assertHasNoFormErrors();

    [$success, $warning] = sentNotifications();

    $successHtml = $success->toEmbeddedHtml();
    $title = trim(Str::betweenFirst($successHtml, '<h3 class="fi-no-notification-title">', '</h3>'));

    // Shown as text (the sanitizer re-encodes it, e.g. `=` → `&#61;`), never as a tag.
    expect(html_entity_decode($title))->toBe('Roteiro importado: <img src=x onerror=alert(1)> elevators — revisão 1')
        ->and($title)->toStartWith('Roteiro importado: &lt;img')
        ->and($successHtml)->not->toContain('<img');

    expect($warning->getTitle())->toBe('Importado com 4 aviso(s)');

    $body = Str::betweenFirst($warning->toEmbeddedHtml(), '<div class="fi-no-notification-body">', '</div>');
    $lines = array_map(static fn (string $line): string => html_entity_decode(trim($line)), explode('<br />', str_replace('<br>', '<br />', $body)));

    expect($lines)->toHaveCount(5)
        ->and($lines[0])->toStartWith('Gerais: Duração estimada da narração')
        ->and($lines[1])->toBe('Cena s003: Pose «<script>alert(2)</script>» não existe no personagem «Guia». Poses disponíveis: pointing.')
        ->and($lines[2])->toStartWith('Cena s004: Pose «thinking»')
        ->and($lines[3])->toStartWith('Cena s006: Pose «waving»')
        ->and($lines[4])->toBe('A lista completa está na página do roteiro.')
        ->and($body)->toContain('&lt;script&gt;')
        ->and($body)->not->toContain('<script>');
});

it('lists at most 5 warnings in the notification', function (): void {
    $warnings = array_map(
        fn (int $i): ImportIssue => new ImportIssue('unknown_pose', "Aviso {$i}", sprintf('/scenes/%d/character/pose', $i), sprintf('s%03d', $i + 1)),
        range(0, 6),
    );

    expect(explode('<br>', ImportScript::warningsBody($warnings)))->toBe([
        'Cena s001: Aviso 0',
        'Cena s002: Aviso 1',
        'Cena s003: Aviso 2',
        'Cena s004: Aviso 3',
        'Cena s005: Aviso 4',
        '… e mais 2 aviso(s).',
        'A lista completa está na página do roteiro.',
    ]);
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
