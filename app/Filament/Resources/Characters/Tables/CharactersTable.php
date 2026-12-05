<?php

declare(strict_types=1);

namespace App\Filament\Resources\Characters\Tables;

use App\Filament\Actions\SafeForceDeleteAction;
use App\Filament\Actions\SafeForceDeleteBulkAction;
use App\Filament\Support\TrashedLabel;
use App\Models\Channel;
use App\Models\Character;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;

final class CharactersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // Soft-deleted channels still hold the character (decision 39): list them too, labelled.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'channels' => fn (Relation $channels): Relation => $channels
                    ->withoutGlobalScope(SoftDeletingScope::class)
                    ->orderBy('name'),
            ]))
            ->columns([
                TextColumn::make('name')
                    ->label('Nome')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('poses_count')
                    ->label('Poses')
                    ->state(fn (Character $record): int => count((array) data_get($record->poses, 'poses', []))),
                TextColumn::make('channels_in_use')
                    ->label('Canais')
                    ->badge()
                    ->state(fn (Character $record): array => $record->channels
                        ->map(fn (Channel $channel): string => (string) TrashedLabel::for($channel, 'name'))
                        ->all())
                    ->placeholder('—'),
            ])
            ->defaultSort('name')
            ->filters([
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
                RestoreAction::make(),
                SafeForceDeleteAction::make()
                    ->failureNotificationBody('O personagem ainda é usado por um canal (inclusive excluído). Ele continua na lista de excluídos.'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                    SafeForceDeleteBulkAction::make(),
                ]),
            ]);
    }
}
