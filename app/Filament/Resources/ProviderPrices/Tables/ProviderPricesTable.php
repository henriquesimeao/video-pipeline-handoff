<?php

declare(strict_types=1);

namespace App\Filament\Resources\ProviderPrices\Tables;

use App\Exceptions\ImmutableRecordException;
use App\Filament\Resources\ProviderPrices\ProviderPriceResource;
use App\Models\ProviderPrice;
use Filament\Actions\DeleteAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * No edit action and no bulk actions: prices are never edited, and each delete checks that the price is unused.
 */
final class ProviderPricesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('provider')
                    ->label('Provedor')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('sku')
                    ->label('SKU')
                    ->fontFamily('mono')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('unit_type')
                    ->label('Unidade'),
                TextColumn::make('unit_price_usd')
                    ->label('Preço por unidade')
                    ->prefix('US$ ')
                    ->fontFamily('mono'),
                // `valid_from` is a calendar date: shown as stored, without converting to the display timezone.
                TextColumn::make('valid_from')
                    ->label('Vigente a partir de')
                    ->date('d/m/Y', timezone: 'UTC')
                    ->sortable(),
                TextColumn::make('current')
                    ->label('Vigente')
                    ->badge()
                    ->color('success')
                    ->state(fn (ProviderPrice $record): ?string => self::isCurrent($record) ? 'Vigente' : null),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('provider')->orderBy('sku')->orderByDesc('valid_from'))
            ->filters([
                SelectFilter::make('provider')
                    ->label('Provedor')
                    ->options(fn (): array => ProviderPrice::query()
                        ->distinct()
                        ->orderBy('provider')
                        ->pluck('provider', 'provider')
                        ->all()),
            ])
            ->recordActions([
                // Hidden and refused for a price in use by ProviderPriceResource::getDeleteAuthorizationResponse().
                DeleteAction::make()
                    ->using(static fn (ProviderPrice $record): bool => self::deleteUnlessInUse($record))
                    ->failureNotificationTitle('Não foi possível excluir o preço')
                    ->failureNotificationBody(ProviderPriceResource::PRICE_IN_USE_MESSAGE),
            ]);
    }

    /**
     * A cost may reference the price between the authorization check and the delete; the model guard then
     * refuses it, and the action shows a failure notification instead of an error page.
     */
    private static function deleteUnlessInUse(ProviderPrice $price): bool
    {
        try {
            return (bool) $price->delete();
        } catch (ImmutableRecordException) {
            return false;
        }
    }

    /**
     * Whether this row is the price in force today for its provider and SKU.
     */
    public static function isCurrent(ProviderPrice $price): bool
    {
        return ProviderPrice::currentFor($price->provider, $price->sku)?->is($price) ?? false;
    }
}
