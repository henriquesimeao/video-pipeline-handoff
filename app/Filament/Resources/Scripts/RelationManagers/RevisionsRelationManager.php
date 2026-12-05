<?php

declare(strict_types=1);

namespace App\Filament\Resources\Scripts\RelationManagers;

use App\Filament\Resources\Scripts\ScriptResource;
use App\Filament\Resources\Scripts\Support\RevisionAttributes;
use App\Models\ScriptRevision;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Revisions of a script. Read-only (revisions are immutable); "Ver" shows that revision's details on the page.
 */
final class RevisionsRelationManager extends RelationManager
{
    protected static string $relationship = 'revisions';

    protected static ?string $title = 'Revisões';

    public const int SHORT_CHECKSUM_LENGTH = 12;

    public function table(Table $table): Table
    {
        return $table
            // Only the columns shown here, never the payload.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->select(RevisionAttributes::listColumns()))
            ->recordTitleAttribute('revision')
            ->modelLabel('revisão')
            ->pluralModelLabel('revisões')
            ->columns([
                TextColumn::make('revision')
                    ->label('Revisão')
                    ->sortable(),
                TextColumn::make('schema_version')
                    ->label('Schema'),
                TextColumn::make('imported_at')
                    ->label('Importada em')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                TextColumn::make('checksum')
                    ->label('Checksum')
                    ->fontFamily('mono')
                    ->formatStateUsing(fn (string $state): string => substr($state, 0, self::SHORT_CHECKSUM_LENGTH))
                    ->tooltip(fn (ScriptRevision $record): string => $record->checksum)
                    ->copyable()
                    ->copyableState(fn (ScriptRevision $record): string => $record->checksum)
                    ->copyMessage('Checksum copiado'),
                TextColumn::make('warnings_count')
                    ->label('Avisos')
                    ->badge()
                    ->state(fn (ScriptRevision $record): int => count(RevisionAttributes::warnings($record)))
                    ->color(fn (int $state): string => $state > 0 ? 'warning' : 'gray'),
            ])
            ->defaultSort('revision', 'desc')
            ->recordActions([
                Action::make('show')
                    ->label('Ver')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (ScriptRevision $record): string => ScriptResource::getUrl('view', [
                        'record' => $this->getOwnerRecord(),
                        'revision' => $record->revision,
                    ])),
            ]);
    }
}
