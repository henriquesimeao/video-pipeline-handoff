<?php

declare(strict_types=1);

namespace App\Filament\Resources\Scripts\Schemas;

use App\Domain\Scripts\NarrationDuration;
use App\Enums\CharacterKind;
use App\Filament\Resources\Scripts\Support\ImportIssueGroups;
use App\Filament\Resources\Scripts\Support\RevisionAttributes;
use App\Filament\Resources\Scripts\Support\RevisionSummary;
use App\Models\Channel;
use App\Models\Character;
use App\Models\ScriptRevision;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\TextSize;
use Illuminate\Support\HtmlString;

/**
 * Details of one script revision (the latest by default, or the one picked in the revisions table):
 * warnings, totals, scenes, shorts and sources.
 */
final class ScriptRevisionDetails
{
    public static function configure(Schema $schema, ?ScriptRevision $revision): Schema
    {
        if ($revision === null) {
            return $schema->components([
                Text::make('Este roteiro ainda não tem revisões.'),
            ]);
        }

        $character = self::channelCharacter($revision);
        $channelHasCharacter = $character !== null;
        $reference = $character !== null && $character->kind === CharacterKind::Reference ? $character : null;
        $summary = new RevisionSummary(
            RevisionAttributes::payload($revision),
            $channelHasCharacter,
            $reference?->expressionDescriptions() ?? [],
        );
        $isCurrent = $revision->revision === $revision->script?->current_revision;
        $warnings = RevisionAttributes::warnings($revision);

        $sections = [
            self::warningsSection($warnings),
            self::totalsSection($summary),
            self::scenesSection($summary, $channelHasCharacter, $reference !== null),
        ];

        if ($reference !== null) {
            $sections[] = self::expressionsSection($reference);
        }

        return $schema
            ->record($revision)
            ->components([
                Section::make(sprintf('Revisão %d%s', $revision->revision, $isCurrent ? ' (atual)' : ''))
                    ->description(sprintf(
                        'Importada em %s · schema %s',
                        RevisionAttributes::importedAt($revision)?->setTimezone((string) config('app.display_timezone'))->format('d/m/Y H:i') ?? '—',
                        $revision->schema_version,
                    ))
                    ->columnSpanFull()
                    ->schema([
                        ...$sections,
                        self::shortsSection($summary),
                        self::sourcesSection($summary),
                    ]),
            ]);
    }

    /**
     * Expression and gesture codes of a `reference` character (decision 100), with their descriptions.
     */
    private static function expressionsSection(Character $character): Section
    {
        $rows = [];
        foreach ($character->expressionDescriptions() as $code => $description) {
            $rows[] = ['code' => $code, 'description' => $description];
        }

        return Section::make(sprintf('Expressões e gestos de %s (%d)', $character->name, count($rows)))
            ->description('Códigos aceitos em «pose» e «emotion» das cenas (maiúsculas ou minúsculas).')
            ->compact()
            ->secondary()
            ->collapsible()
            ->schema($rows === []
                ? [Text::make('O personagem não tem expressões cadastradas.')]
                : [
                    RepeatableEntry::make('expressions_list')
                        ->hiddenLabel()
                        ->state($rows)
                        ->table([
                            TableColumn::make('Código')->width('6rem'),
                            TableColumn::make('Expressão ou gesto'),
                        ])
                        ->schema([
                            TextEntry::make('code')->fontFamily(FontFamily::Mono),
                            TextEntry::make('description')->placeholder('—'),
                        ]),
                ]);
    }

    /**
     * @param  list<array<string, mixed>>  $warnings
     */
    private static function warningsSection(array $warnings): Section
    {
        $rows = [];
        foreach (ImportIssueGroups::group($warnings) as $group) {
            foreach ($group['issues'] as $issue) {
                $rows[] = ['location' => $group['label'], ...$issue];
            }
        }

        return Section::make(sprintf('Avisos (%d)', count($rows)))
            ->compact()
            ->secondary()
            ->schema($rows === []
                ? [Text::make('Nenhum aviso nesta revisão.')]
                : [
                    RepeatableEntry::make('warnings_list')
                        ->hiddenLabel()
                        ->state($rows)
                        ->table([
                            TableColumn::make('Local')->width('10rem'),
                            TableColumn::make('Aviso'),
                            TableColumn::make('Caminho')->width('16rem'),
                        ])
                        ->schema([
                            TextEntry::make('location'),
                            TextEntry::make('message')->color('warning'),
                            TextEntry::make('path')
                                ->fontFamily(FontFamily::Mono)
                                ->size(TextSize::ExtraSmall)
                                ->placeholder('—'),
                        ]),
                ]);
    }

    private static function totalsSection(RevisionSummary $summary): Section
    {
        $totals = $summary->totals();

        return Section::make('Totais')
            ->compact()
            ->secondary()
            ->schema([
                Grid::make(4)->schema([
                    TextEntry::make('total_scenes')->label('Cenas')->state($totals['scenes']),
                    TextEntry::make('total_words')->label('Palavras')->state($totals['words']),
                    TextEntry::make('total_estimated')
                        ->label('Duração estimada')
                        ->state($totals['estimated'])
                        ->helperText(sprintf('a %d palavras/min', NarrationDuration::WORDS_PER_MINUTE)),
                    TextEntry::make('total_target')->label('Duração alvo')->state($totals['target'])->placeholder('—'),
                ]),
            ]);
    }

    /**
     * The character of the script's channel (soft-deleted channel or not), or null when there is none or the
     * character is soft-deleted.
     */
    private static function channelCharacter(ScriptRevision $revision): ?Character
    {
        $channelId = $revision->script?->channel_id;

        if ($channelId === null) {
            return null;
        }

        // `Channel::character()` hides soft-deleted characters.
        return Channel::withTrashed()->find($channelId)?->character;
    }

    private static function scenesSection(RevisionSummary $summary, bool $channelHasCharacter, bool $referenceCharacter = false): Section
    {
        $columns = [
            TableColumn::make('Cena')->width('5rem'),
            TableColumn::make('Seção'),
            TableColumn::make('Narração'),
            TableColumn::make('Palavras')->width('6rem'),
            TableColumn::make('Duração est.')->width('7rem'),
            TableColumn::make('Visual'),
            TableColumn::make('Pose'),
        ];
        $entries = [
            TextEntry::make('scene_id')->fontFamily(FontFamily::Mono),
            TextEntry::make('section')->placeholder('—'),
            TextEntry::make('narration')
                ->formatStateUsing(fn (string $state): string|HtmlString => RevisionSummary::narrationExcerpt($state)),
            TextEntry::make('words'),
            TextEntry::make('estimated'),
            TextEntry::make('visual'),
            TextEntry::make('pose')->placeholder('—'),
        ];

        // Reference characters: pose and emotion are expression codes, shown with their descriptions (decision 100).
        if ($referenceCharacter) {
            $columns[] = TableColumn::make('Emoção');
            $entries[] = TextEntry::make('emotion')->placeholder('—');
        }

        return Section::make('Cenas')
            ->description($channelHasCharacter
                ? null
                : 'O canal não tem personagem (ou ele foi excluído): as poses do roteiro são ignoradas.')
            ->compact()
            ->secondary()
            ->schema([
                RepeatableEntry::make('scenes_list')
                    ->hiddenLabel()
                    ->state($summary->scenes())
                    ->table($columns)
                    ->schema($entries),
            ]);
    }

    private static function shortsSection(RevisionSummary $summary): Section
    {
        $shorts = $summary->shorts();

        return Section::make(sprintf('Shorts (%d)', count($shorts)))
            ->compact()
            ->secondary()
            ->schema($shorts === []
                ? [Text::make('Nenhum short nesta revisão.')]
                : [
                    RepeatableEntry::make('shorts_list')
                        ->hiddenLabel()
                        ->state($shorts)
                        ->table([
                            TableColumn::make('Short')->width('5rem'),
                            TableColumn::make('Título'),
                            TableColumn::make('Cenas'),
                            TableColumn::make('Duração est. (com hook)')->width('10rem'),
                        ])
                        ->schema([
                            TextEntry::make('short_id')->fontFamily(FontFamily::Mono),
                            TextEntry::make('title'),
                            TextEntry::make('scene_ids')->badge(),
                            TextEntry::make('estimated'),
                        ]),
                ]);
    }

    private static function sourcesSection(RevisionSummary $summary): Section
    {
        $sources = array_map(static fn (array $source): array => [
            ...$source,
            'link' => RevisionSummary::sourceLink($source['title'], $source['url']),
        ], $summary->sources());

        return Section::make(sprintf('Fontes (%d)', count($sources)))
            ->compact()
            ->secondary()
            ->schema($sources === []
                ? [Text::make('Nenhuma fonte nesta revisão.')]
                : [
                    RepeatableEntry::make('sources_list')
                        ->hiddenLabel()
                        ->state($sources)
                        ->table([
                            TableColumn::make('Fonte')->width('5rem'),
                            TableColumn::make('Título'),
                            TableColumn::make('Acesso')->width('8rem'),
                        ])
                        ->schema([
                            TextEntry::make('source_id')->fontFamily(FontFamily::Mono),
                            TextEntry::make('link'),
                            TextEntry::make('accessed_on')->placeholder('—'),
                        ]),
                ]);
    }
}
