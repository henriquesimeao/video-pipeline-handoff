<?php

declare(strict_types=1);

namespace App\Filament\Resources\Channels\Tables;

use App\Enums\Renderer;
use App\Filament\Actions\SafeForceDeleteAction;
use App\Filament\Actions\SafeForceDeleteBulkAction;
use App\Filament\Support\TrashedLabel;
use App\Models\Channel;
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

final class ChannelsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // Show the voice and character even when they are soft-deleted (decision 44): the channel still points to them.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'voice' => fn (Relation $voice): Relation => $voice->withoutGlobalScope(SoftDeletingScope::class),
                'character' => fn (Relation $character): Relation => $character->withoutGlobalScope(SoftDeletingScope::class),
            ]))
            ->columns([
                // The Claude skill needs this UUID as `channel_id` (decision 24).
                TextColumn::make('id')
                    ->label('ID')
                    ->fontFamily('mono')
                    ->size('xs')
                    ->copyable()
                    ->copyMessage('ID do canal copiado')
                    ->icon('heroicon-m-clipboard-document')
                    ->iconPosition('after'),
                TextColumn::make('name')
                    ->label('Nome')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('slug')
                    ->label('Slug')
                    ->searchable(),
                TextColumn::make('language')
                    ->label('Idioma'),
                TextColumn::make('voice_name')
                    ->label('Voz')
                    ->state(fn (Channel $record): ?string => TrashedLabel::for($record->voice, 'name'))
                    ->placeholder('—'),
                TextColumn::make('character_name')
                    ->label('Personagem')
                    ->state(fn (Channel $record): ?string => TrashedLabel::for($record->character, 'name'))
                    ->placeholder('—'),
                TextColumn::make('default_renderer')
                    ->label('Renderizador')
                    ->badge()
                    ->formatStateUsing(fn (Renderer $state): string => $state->label())
                    ->color(fn (Renderer $state): string => match ($state) {
                        Renderer::HyperFrames => 'info',
                        Renderer::Remotion => 'warning',
                    }),
                TextColumn::make('budget_long_usd')
                    ->label('Orçamento longo')
                    ->money('USD', locale: 'pt_BR'),
                TextColumn::make('budget_short_usd')
                    ->label('Orçamento Short')
                    ->money('USD', locale: 'pt_BR'),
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
                    ->failureNotificationBody('O canal ainda tem templates ou roteiros (inclusive excluídos). Ele continua na lista de excluídos.'),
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
