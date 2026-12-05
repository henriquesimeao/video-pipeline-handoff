<?php

declare(strict_types=1);

namespace App\Filament\Resources\Channels\Tables;

use App\Enums\Renderer;
use App\Filament\Actions\SafeForceDeleteAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class ChannelsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['voice', 'character']))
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
                TextColumn::make('voice.name')
                    ->label('Voz')
                    ->placeholder('—'),
                TextColumn::make('character.name')
                    ->label('Personagem')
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
                    ForceDeleteBulkAction::make(),
                ]),
            ]);
    }
}
