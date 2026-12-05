<?php

declare(strict_types=1);

namespace App\Filament\Resources\Voices\Tables;

use App\Filament\Actions\SafeForceDeleteAction;
use App\Filament\Actions\SafeForceDeleteBulkAction;
use App\Filament\Support\TrashedLabel;
use App\Models\Voice;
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

final class VoicesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // Show the channel even when it is soft-deleted: it still holds the voice (decision 39).
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'channel' => fn (Relation $channel): Relation => $channel->withoutGlobalScope(SoftDeletingScope::class),
            ]))
            ->columns([
                TextColumn::make('name')
                    ->label('Nome')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('provider')
                    ->label('Provedor'),
                TextColumn::make('provider_voice_id')
                    ->label('ID da voz no provedor')
                    ->searchable(),
                TextColumn::make('model_id')
                    ->label('Modelo'),
                TextColumn::make('language')
                    ->label('Idioma'),
                TextColumn::make('channel_in_use')
                    ->label('Canal')
                    ->state(fn (Voice $record): ?string => TrashedLabel::for($record->channel, 'name'))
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
                    ->failureNotificationBody('A voz ainda é usada por um canal (inclusive excluído). Ela continua na lista de excluídos.'),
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
