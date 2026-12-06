<?php

declare(strict_types=1);

namespace App\Filament\Resources\Characters\Tables;

use App\Enums\CharacterKind;
use App\Filament\Support\TrashedLabel;
use App\Models\Channel;
use App\Models\Character;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * Characters list. Soft-deleting keeps the images (decision 29); force delete is not offered (decision 100), so a
 * character's images and its history are never lost from the panel.
 */
final class CharactersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                // Soft-deleted channels still hold the character (decision 39): list them too, labelled.
                'channels' => fn (Relation $channels): Relation => $channels
                    ->withoutGlobalScope(SoftDeletingScope::class)
                    ->orderBy('name'),
                // Enough for `isReady()` without one query per row.
                'images' => fn (Relation $images): Relation => $images->where('approved', true),
            ]))
            ->columns([
                TextColumn::make('name')
                    ->label('Nome')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('kind')
                    ->label('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (CharacterKind $state): string => $state->label())
                    ->color(fn (CharacterKind $state): string => $state === CharacterKind::Reference ? 'info' : 'gray'),
                TextColumn::make('ready')
                    ->label('Pronto')
                    ->badge()
                    ->state(fn (Character $record): string => $record->isReady() ? 'Pronto' : 'Incompleto')
                    ->color(fn (string $state): string => $state === 'Pronto' ? 'success' : 'warning')
                    ->tooltip(fn (Character $record): ?string => $record->isReady() ? null : self::notReadyReason($record)),
                TextColumn::make('poses_count')
                    ->label('Poses / expressões')
                    ->state(fn (Character $record): int => $record->kind === CharacterKind::Reference
                        ? count($record->expressionCodes())
                        : count((array) data_get($record->poses, 'poses', []))),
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
                ViewAction::make(),
                EditAction::make(),
                DeleteAction::make(),
                RestoreAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ]);
    }

    public static function notReadyReason(Character $character): string
    {
        return $character->kind === CharacterKind::Reference
            ? 'Falta aprovar a folha de personagem e o cenário.'
            : 'Falta a pasta dos sprites ou pelo menos uma pose.';
    }
}
