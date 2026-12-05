<?php

declare(strict_types=1);

namespace App\Filament\Resources\Scripts\Tables;

use App\Enums\ScriptFormat;
use App\Filament\Resources\Scripts\Support\RevisionAttributes;
use App\Filament\Support\TrashedLabel;
use App\Models\Channel;
use App\Models\Script;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * Only a view action and no bulk actions: scripts are never edited or deleted from the panel.
 */
final class ScriptsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                // Scripts of a soft-deleted channel stay listed, with the channel labelled "(excluído)".
                'channel' => fn (Relation $relation): Builder => $relation->getQuery()->withoutGlobalScope(SoftDeletingScope::class),
                'latestRevision' => fn (Relation $relation): Builder => $relation->getQuery()->select(RevisionAttributes::listColumns()),
            ]))
            ->columns([
                TextColumn::make('title')
                    ->label('Título')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('channel.name')
                    ->label('Canal')
                    ->state(fn (Script $record): ?string => TrashedLabel::for($record->channel, 'name')),
                TextColumn::make('format')
                    ->label('Formato')
                    ->badge()
                    ->formatStateUsing(fn (ScriptFormat $state): string => $state->label())
                    ->color(fn (ScriptFormat $state): string => match ($state) {
                        ScriptFormat::Long => 'info',
                        ScriptFormat::Short => 'success',
                    }),
                TextColumn::make('current_revision')
                    ->label('Revisão atual')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('latestRevision.imported_at')
                    ->label('Última importação')
                    ->dateTime('d/m/Y H:i'),
                TextColumn::make('warnings_count')
                    ->label('Avisos')
                    ->badge()
                    ->state(fn (Script $record): int => self::warningsCount($record))
                    ->color(fn (int $state): string => $state > 0 ? 'warning' : 'gray'),
            ])
            ->defaultSort('updated_at', 'desc')
            ->filters([
                SelectFilter::make('channel_id')
                    ->label('Canal')
                    ->options(fn (): array => Channel::withTrashed()
                        ->orderBy('name')
                        ->get()
                        ->mapWithKeys(fn (Channel $channel): array => [$channel->getKey() => (string) TrashedLabel::for($channel, 'name')])
                        ->all()),
                SelectFilter::make('format')
                    ->label('Formato')
                    ->options(collect(ScriptFormat::cases())
                        ->mapWithKeys(fn (ScriptFormat $format): array => [$format->value => $format->label()])
                        ->all()),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * Warnings stored on the latest revision (decision 35).
     */
    public static function warningsCount(Script $script): int
    {
        $latest = $script->latestRevision;

        return $latest === null ? 0 : count(RevisionAttributes::warnings($latest));
    }
}
