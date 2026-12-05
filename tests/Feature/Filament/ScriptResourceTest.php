<?php

declare(strict_types=1);

use App\Domain\Scripts\ScriptChecksum;
use App\Enums\ScriptFormat;
use App\Filament\Pages\ImportScript;
use App\Filament\Resources\Scripts\Pages\ListScripts;
use App\Filament\Resources\Scripts\Pages\ViewScript;
use App\Filament\Resources\Scripts\RelationManagers\RevisionsRelationManager;
use App\Filament\Resources\Scripts\ScriptResource;
use App\Filament\Resources\Scripts\Support\RevisionAttributes;
use App\Models\Channel;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Template;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Tests\Support\ScriptFixtures;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create());
});

/**
 * Imports the contract example (optionally changed) into the example channel and returns the script.
 *
 * @param  (callable(array<string, mixed>): array<string, mixed>)|null  $mutate
 */
function importedExample(?callable $mutate = null): Script
{
    if (Channel::query()->whereKey(ScriptFixtures::EXAMPLE_CHANNEL_ID)->doesntExist()) {
        ScriptFixtures::exampleChannel();
    }

    $result = importScript($mutate === null ? ScriptFixtures::exampleJson() : ScriptFixtures::mutated($mutate));

    expect($result->errors)->toBe([]);

    return $result->script ?? throw new RuntimeException('Import failed.');
}

/**
 * Imports revision 2 of `$script` with a new title.
 */
function importSecondRevision(Script $script, string $title = 'Why elevators (almost) never fall'): ScriptRevision
{
    $result = importScript(ScriptFixtures::mutated(function (array $payload) use ($script, $title): array {
        $payload = ['script_id' => $script->getKey(), ...$payload];
        $payload['revision'] = 2;
        $payload['title'] = $title;

        return $payload;
    }));

    expect($result->errors)->toBe([]);

    return $result->revision ?? throw new RuntimeException('Import failed.');
}

it('is grouped under "Roteiros"', function (): void {
    expect(ScriptResource::getNavigationGroup())->toBe('Roteiros')
        ->and(ScriptResource::getNavigationLabel())->toBe('Roteiros');

    $this->get(ScriptResource::getUrl('index'))->assertOk()->assertSee('Roteiros');
});

describe('read-only (revisions are immutable)', function (): void {
    it('has no create or edit page, route or permission', function (): void {
        $script = importedExample();

        expect(array_keys(ScriptResource::getPages()))->toBe(['index', 'view'])
            ->and(ScriptResource::canCreate())->toBeFalse()
            ->and(ScriptResource::canEdit($script))->toBeFalse()
            ->and(ScriptResource::canDelete($script))->toBeFalse()
            ->and(ScriptResource::canDeleteAny())->toBeFalse()
            ->and(Route::has('filament.admin.resources.scripts.create'))->toBeFalse()
            ->and(Route::has('filament.admin.resources.scripts.edit'))->toBeFalse();
    });

    it('has no create, edit, delete or bulk actions in the list', function (): void {
        $script = importedExample();

        $component = Livewire::test(ListScripts::class)
            ->assertActionDoesNotExist('create')
            ->assertActionDoesNotExist(TestAction::make('edit')->table($script))
            ->assertActionDoesNotExist(TestAction::make('delete')->table($script))
            ->assertActionExists(TestAction::make('view')->table($script));

        $table = $component->instance()->getTable();

        expect($table->getBulkActions())->toBe([])
            ->and($table->isSelectionEnabled())->toBeFalse();
    });

    it('has no edit or delete action on the view page nor in the revisions table', function (): void {
        $script = importedExample();
        $revision = $script->revisions()->sole();

        Livewire::test(ViewScript::class, ['record' => $script->getKey()])
            ->assertActionDoesNotExist('edit')
            ->assertActionDoesNotExist('delete');

        Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $script, 'pageClass' => ViewScript::class])
            ->assertActionDoesNotExist(TestAction::make('create')->table())
            ->assertActionDoesNotExist(TestAction::make('edit')->table($revision))
            ->assertActionDoesNotExist(TestAction::make('delete')->table($revision));
    });
});

describe('list', function (): void {
    it('shows title, channel, format, revision, last import and warnings', function (): void {
        $this->travelTo('2026-12-05 18:30:00'); // UTC → 15:30 in São Paulo
        $script = importedExample();

        Livewire::test(ListScripts::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$script])
            ->assertTableColumnStateSet('title', 'Why elevators almost never fall', $script)
            ->assertTableColumnStateSet('channel.name', 'Canal Exemplo', $script)
            ->assertTableColumnFormattedStateSet('format', 'Longo', $script)
            ->assertTableColumnStateSet('current_revision', 1, $script)
            ->assertTableColumnStateSet('warnings_count', 1, $script)
            ->assertTableColumnExists('warnings_count', fn (TextColumn $column): bool => $column->getColor(1) === 'warning'
                && $column->getColor(0) === 'gray', $script);

        // The panel shows dates in São Paulo time (set when the panel boots, so checked over HTTP).
        $this->get(ScriptResource::getUrl('index'))
            ->assertOk()
            ->assertSee('05/12/2026 15:30');
    });

    it('counts the warnings of the latest revision', function (): void {
        $script = importedExample();
        // Revision 2 matches its 1:00 target: no duration warning.
        $result = importScript(ScriptFixtures::mutated(function (array $payload) use ($script): array {
            $payload = ['script_id' => $script->getKey(), ...$payload];
            $payload['revision'] = 2;
            $payload['target_duration_sec'] = 60;

            return $payload;
        }));
        expect($result->ok)->toBeTrue();

        Livewire::test(ListScripts::class)
            ->assertTableColumnStateSet('current_revision', 2, $script)
            ->assertTableColumnStateSet('warnings_count', 0, $script);
    });

    it('labels a soft-deleted channel', function (): void {
        $script = importedExample();
        Channel::query()->findOrFail(ScriptFixtures::EXAMPLE_CHANNEL_ID)->delete();

        Livewire::test(ListScripts::class)
            ->assertCanSeeTableRecords([$script])
            ->assertTableColumnStateSet('channel.name', 'Canal Exemplo (excluído)', $script);
    });

    it('filters by channel and by format', function (): void {
        $example = importedExample();
        $short = Script::factory()->create(['format' => ScriptFormat::Short]);
        ScriptRevision::factory()->for($short)->create();

        Livewire::test(ListScripts::class)
            ->filterTable('channel_id', ScriptFixtures::EXAMPLE_CHANNEL_ID)
            ->assertCanSeeTableRecords([$example])
            ->assertCanNotSeeTableRecords([$short])
            ->resetTableFilters()
            ->filterTable('format', 'short')
            ->assertCanSeeTableRecords([$short])
            ->assertCanNotSeeTableRecords([$example]);
    });

    it('links to the import page', function (): void {
        Livewire::test(ListScripts::class)
            ->assertActionExists('import')
            ->assertActionHasUrl('import', ImportScript::getUrl());
    });
});

describe('view page', function (): void {
    it('shows the header with the script id to copy', function (): void {
        $script = importedExample();

        $this->get(ScriptResource::getUrl('view', ['record' => $script]))
            ->assertOk()
            ->assertSee('Why elevators almost never fall')
            ->assertSee('Canal Exemplo')
            ->assertSee('Longo')
            ->assertSee('ID do roteiro (script_id)')
            ->assertSee($script->getKey());

        Livewire::test(ViewScript::class, ['record' => $script->getKey()])
            ->assertSchemaStateSet(['id' => $script->getKey(), 'current_revision' => 1], 'infolist');
    });

    it('shows the scenes table, the totals, the shorts and the sources', function (): void {
        $script = importedExample();

        $response = $this->get(ScriptResource::getUrl('view', ['record' => $script]))->assertOk();

        $response
            ->assertSee('Revisão 1 (atual)')
            ->assertSee('schema 1.0.0')
            // Scenes: id, section, excerpt, words, estimate at 150 wpm, visual, pose.
            ->assertSeeInOrder(['s001', 'Intro', 'Every day you step into a metal box', '25', '0:10', 'character', 'pointing'])
            ->assertSeeInOrder(['s002', 'The safety brake', '27', '0:11', 'template · timeline'])
            ->assertSeeInOrder(['s005', 'Modern elevator shafts', '11', '0:04', 'stock'])
            // Narrations over 80 characters expand to the full text.
            ->assertSeeHtml('<details><summary style="cursor: pointer">Every day you step into a metal box')
            ->assertSee('Why?')
            // Totals: 130 words ≈ 0:52 against a 25:00 target.
            ->assertSeeInOrder(['Totais', 'Cenas', '6', 'Palavras', '130', 'Duração estimada', '0:52', 'Duração alvo', '25:00'])
            // Short: hook (9 words) + s002 + s003 (50 words) = 59 words ≈ 0:24.
            ->assertSeeInOrder(['Shorts (1)', 'sh01', 'The man who cut his own elevator rope', 's002', 's003', '0:24'])
            ->assertSeeInOrder(['Fontes (2)', 'src01', 'Elisha Otis - Wikipedia', '2026-12-05', 'src02'])
            ->assertSeeHtml('<a href="https://en.wikipedia.org/wiki/Elisha_Otis" target="_blank" rel="noopener noreferrer"');
    });

    it('shows another revision when picked in the revisions table', function (): void {
        $script = importedExample();
        importSecondRevision($script);

        $this->get(ScriptResource::getUrl('view', ['record' => $script]))
            ->assertSee('Revisão 2 (atual)')
            ->assertSee('Baixar JSON (revisão 2)');

        $this->get(ScriptResource::getUrl('view', ['record' => $script, 'revision' => 1]))
            ->assertOk()
            ->assertSee('Revisão 1')
            ->assertDontSee('Revisão 2 (atual)')
            ->assertSee('Baixar JSON (revisão 1)')
            ->assertSee('Avisos (1)');

        // An unknown number falls back to the latest revision.
        $this->get(ScriptResource::getUrl('view', ['record' => $script, 'revision' => 9]))
            ->assertSee('Revisão 2 (atual)');
    });

    it('lists the revisions with a short checksum and a link to each one', function (): void {
        $script = importedExample();
        $second = importSecondRevision($script);
        $first = $script->revisions()->where('revision', 1)->sole();

        Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $script, 'pageClass' => ViewScript::class])
            ->assertOk()
            ->assertCanSeeTableRecords([$second, $first], inOrder: true)
            ->assertTableColumnStateSet('schema_version', '1.0.0', $first)
            ->assertTableColumnFormattedStateSet('checksum', substr($first->checksum, 0, 12), $first)
            ->assertTableColumnStateSet('warnings_count', 1, $first)
            ->assertTableColumnExists('checksum', fn (TextColumn $column): bool => $column->isCopyable($first->checksum)
                && $column->getCopyableState($first->checksum) === $first->checksum, $first)
            ->assertActionHasUrl(
                TestAction::make('show')->table($first),
                ScriptResource::getUrl('view', ['record' => $script, 'revision' => 1]),
            );
    });

    it('downloads the revision payload as pretty-printed JSON with the same checksum', function (): void {
        // `{}` must stay an object in the download (the array cast would turn it into `[]`).
        $script = importedExample(function (array $payload): array {
            $payload['scenes'][4]['character'] = new stdClass;

            return $payload;
        });
        $revision = $script->revisions()->sole();

        $component = Livewire::test(ViewScript::class, ['record' => $script->getKey()])
            ->callAction('downloadJson')
            ->assertFileDownloaded('why-elevators-almost-never-fall.r1.json', contentType: 'application/json; charset=UTF-8');

        $contents = base64_decode((string) data_get($component->effects, 'download.content'), true);

        expect($contents)->toBeString()
            ->and(ScriptChecksum::forJson((string) $contents))->toBe($revision->checksum)
            ->and($contents)->toContain("\n    \"schema_version\": \"1.0.0\"")
            ->and($contents)->toContain('"character": {}')
            ->and(json_decode((string) $contents, true))->toBeJsonEquivalentTo($revision->payload);

        // The downloaded file is the same script: importing it again is refused.
        expect(issueCodes(importScript((string) $contents)))->toContain('duplicate_payload');
    });

    it('downloads the picked revision', function (): void {
        $script = importedExample();
        importSecondRevision($script, 'A newer title');

        Livewire::test(ViewScript::class, ['record' => $script->getKey()])
            ->callAction('downloadJson')
            ->assertFileDownloaded('a-newer-title.r2.json');

        Livewire::withQueryParams(['revision' => '1'])
            ->test(ViewScript::class, ['record' => $script->getKey()])
            ->callAction('downloadJson')
            ->assertFileDownloaded('why-elevators-almost-never-fall.r1.json');
    });
});

describe('fixes from the T05 review', function (): void {
    it('falls back to the latest revision for a non-numeric ?revision', function (): void {
        $script = importedExample();
        importSecondRevision($script);

        $this->get(ScriptResource::getUrl('view', ['record' => $script, 'revision' => 'abc']))
            ->assertOk()
            ->assertSee('Revisão 2 (atual)')
            ->assertSee('Baixar JSON (revisão 2)');

        Livewire::withQueryParams(['revision' => 'abc'])
            ->test(ViewScript::class, ['record' => $script->getKey()])
            ->callAction('downloadJson')
            ->assertFileDownloaded('why-elevators-almost-never-fall.r2.json');
    });

    it('escapes every value of the script on the view page', function (): void {
        ScriptFixtures::exampleChannel(poses: ['pointing']);

        $script = importedExample(function (array $payload): array {
            $payload['title'] = '<script>alert(1)</script> elevators';
            $payload['scenes'][0]['section'] = '<img src=x onerror=alert(2)>';
            $payload['scenes'][0]['narration'] .= ' <b>bold</b> <script>alert(3)</script>';
            $payload['scenes'][4]['narration'] = '<script>alert(4)</script> short';
            $payload['scenes'][2]['character']['pose'] = '<img src=x onerror=alert(5)>';
            $payload['shorts'][0]['title'] = '<script>alert(6)</script> short title';
            $payload['sources'][0]['title'] = '<img src=x onerror=alert(7)>';

            return $payload;
        });

        expect(RevisionAttributes::warnings($script->revisions()->sole()))->not->toBe([]);

        $response = $this->get(ScriptResource::getUrl('view', ['record' => $script]))->assertOk();

        $response
            ->assertSee('<script>alert(1)</script> elevators')
            ->assertSee('<img src=x onerror=alert(2)>')
            ->assertSee('<b>bold</b> <script>alert(3)</script>')
            ->assertSee('<script>alert(4)</script> short')
            // Pose column and the stored unknown_pose warning.
            ->assertSee('Pose «<img src=x onerror=alert(5)>» não existe')
            ->assertSee('<script>alert(6)</script> short title')
            ->assertSee('<img src=x onerror=alert(7)>');

        foreach (range(1, 7) as $i) {
            $response
                ->assertDontSee("<script>alert({$i})", false)
                ->assertDontSee("<img src=x onerror=alert({$i})", false);
        }

        $response->assertDontSee('<b>bold</b>', false);
    });

    it('downloads a file with integral floats that keeps the checksum and is refused on re-import (decision 45)', function (): void {
        Template::factory()->create([
            'key' => 'zoom_card',
            'params_schema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => ['zoom' => ['type' => 'number'], 'ratio' => ['type' => 'number']],
            ],
        ]);

        $script = importedExample(function (array $payload): array {
            $payload['scenes'][4]['visual'] = ['type' => 'template', 'template' => 'zoom_card', 'params' => ['zoom' => 1.0, 'ratio' => 0.5]];

            return $payload;
        });
        $revision = $script->revisions()->sole();

        $component = Livewire::test(ViewScript::class, ['record' => $script->getKey()])
            ->callAction('downloadJson')
            ->assertFileDownloaded('why-elevators-almost-never-fall.r1.json');

        $contents = (string) base64_decode((string) data_get($component->effects, 'download.content'), true);

        expect(data_get(json_decode($contents, true), 'scenes.4.visual.params'))->toEqual(['zoom' => 1, 'ratio' => 0.5])
            ->and(ScriptChecksum::forJson($contents))->toBe($revision->checksum)
            ->and(issueCodes(importScript($contents)))->toBe(['duplicate_payload']);
    });

    it('redirects guests from the list, the view page and the download', function (): void {
        $user = auth()->user();
        $script = importedExample();
        $viewUrl = ScriptResource::getUrl('view', ['record' => $script]);

        // A real Livewire request for "Baixar JSON", built from the page the signed-in user received.
        $html = $this->get($viewUrl)->assertOk()->getContent();
        $componentName = Livewire::test(ViewScript::class, ['record' => $script->getKey()])->snapshot['memo']['name'];
        $download = function () use ($html, $componentName): TestResponse {
            // Each call is a new HTTP request: Livewire skips persistent middleware already applied in the same one.
            Livewire::flushState();

            return $this->call(
                'POST',
                app(HandleRequests::class)->getUpdateUri(),
                server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_LIVEWIRE' => '1'],
                content: json_encode(['components' => [[
                    'snapshot' => livewireSnapshot((string) $html, $componentName),
                    'updates' => [],
                    'calls' => [['path' => '', 'method' => 'mountAction', 'params' => ['downloadJson']]],
                ]]], JSON_THROW_ON_ERROR),
            );
        };

        auth()->logout();

        $this->get(ScriptResource::getUrl('index'))->assertRedirect('/admin/login');
        $this->get($viewUrl)->assertRedirect('/admin/login');
        $download()->assertRedirect('/admin/login');

        // Signed in again, the same request downloads the file (the request above was well-formed).
        $this->actingAs($user);
        $download()->assertOk()->assertJsonPath('components.0.effects.download.name', 'why-elevators-almost-never-fall.r1.json');
    });

    it('does not load the payload in the scripts list nor in the revisions table', function (): void {
        $script = importedExample();
        importSecondRevision($script);

        $listed = Livewire::test(ListScripts::class)->instance()->getTableRecords()->sole();

        expect($listed->latestRevision)->not->toBeNull()
            ->and($listed->latestRevision?->revision)->toBe(2)
            ->and(array_keys($listed->latestRevision?->getAttributes() ?? []))->toEqualCanonicalizing(RevisionAttributes::LIST_COLUMNS);

        $revisions = Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $script, 'pageClass' => ViewScript::class])
            ->instance()
            ->getTableRecords();

        expect($revisions)->toHaveCount(2);

        foreach ($revisions as $revision) {
            expect(array_keys($revision->getAttributes()))->toEqualCanonicalizing(RevisionAttributes::LIST_COLUMNS);
        }
    });

    it('shows no pose when the channel has no character', function (): void {
        ScriptFixtures::exampleChannel(poses: null);
        $script = importedExample();

        $this->get(ScriptResource::getUrl('view', ['record' => $script]))
            ->assertOk()
            ->assertSee('O canal não tem personagem (ou ele foi excluído): as poses do roteiro são ignoradas.')
            ->assertDontSee('pointing')
            ->assertDontSee('explaining');
    });

    it('shows no pose when the channel character was soft-deleted', function (): void {
        $channel = ScriptFixtures::exampleChannel();
        $script = importedExample();

        $this->get(ScriptResource::getUrl('view', ['record' => $script]))
            ->assertOk()
            ->assertSeeInOrder(['s001', 'Intro', 'pointing'])
            ->assertDontSee('as poses do roteiro são ignoradas');

        $channel->character?->delete();

        $this->get(ScriptResource::getUrl('view', ['record' => $script]))
            ->assertOk()
            ->assertSee('as poses do roteiro são ignoradas')
            ->assertDontSee('pointing')
            ->assertDontSee('waving');
    });
});

/**
 * The `wire:snapshot` JSON of the component named `$name` in a rendered page.
 */
function livewireSnapshot(string $html, string $name): string
{
    preg_match_all('/wire:snapshot="([^"]*)"/', $html, $matches);

    foreach ($matches[1] as $attribute) {
        $json = htmlspecialchars_decode($attribute, ENT_QUOTES);

        if (data_get(json_decode($json, true), 'memo.name') === $name) {
            return $json;
        }
    }

    throw new RuntimeException("No snapshot for component {$name}.");
}
