<?php

declare(strict_types=1);

use App\Domain\Scripts\ScriptChecksum;
use App\Enums\ScriptFormat;
use App\Filament\Pages\ImportScript;
use App\Filament\Resources\Scripts\Pages\ListScripts;
use App\Filament\Resources\Scripts\Pages\ViewScript;
use App\Filament\Resources\Scripts\RelationManagers\RevisionsRelationManager;
use App\Filament\Resources\Scripts\ScriptResource;
use App\Models\Channel;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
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
