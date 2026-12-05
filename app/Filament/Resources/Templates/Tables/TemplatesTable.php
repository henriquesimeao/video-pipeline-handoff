<?php

declare(strict_types=1);

namespace App\Filament\Resources\Templates\Tables;

use App\Filament\Actions\SafeForceDeleteAction;
use App\Filament\Actions\SafeForceDeleteBulkAction;
use App\Filament\Support\TrashedLabel;
use App\Models\Channel;
use App\Models\Template;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;

final class TemplatesTable
{
    public const string GLOBAL_SCOPE = 'global';

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'channel' => fn (Relation $channel): Relation => $channel->withoutGlobalScope(SoftDeletingScope::class),
            ]))
            ->columns([
                TextColumn::make('key')
                    ->label('Chave')
                    ->fontFamily('mono')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('scope')
                    ->label('Escopo')
                    ->badge()
                    ->state(fn (Template $record): string => TrashedLabel::for($record->channel, 'name') ?? 'Global')
                    ->color(fn (Template $record): string => $record->channel_id === null ? 'gray' : 'info'),
            ])
            ->defaultSort('key')
            ->filters([
                SelectFilter::make('scope')
                    ->label('Escopo')
                    ->options(fn (): array => [
                        self::GLOBAL_SCOPE => 'Global',
                        ...Channel::query()->orderBy('name')->pluck('name', 'id')->all(),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        self::GLOBAL_SCOPE => $query->whereNull('channel_id'),
                        default => $query->where('channel_id', $data['value']),
                    }),
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
                RestoreAction::make(),
                SafeForceDeleteAction::make(),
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
