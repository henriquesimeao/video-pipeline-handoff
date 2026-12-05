<?php

declare(strict_types=1);

namespace App\Filament\Resources\ProviderPrices;

use App\Filament\Resources\ProviderPrices\Pages\CreateProviderPrice;
use App\Filament\Resources\ProviderPrices\Pages\ListProviderPrices;
use App\Filament\Resources\ProviderPrices\Schemas\ProviderPriceForm;
use App\Filament\Resources\ProviderPrices\Tables\ProviderPricesTable;
use App\Models\ProviderPrice;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Prices are created, listed and deleted (while unused), never edited (decision 40):
 * to change a price, create a new row with a new `valid_from`.
 */
final class ProviderPriceResource extends Resource
{
    protected static ?string $model = ProviderPrice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCurrencyDollar;

    protected static string|UnitEnum|null $navigationGroup = 'Cadastros';

    protected static ?int $navigationSort = 5;

    protected static ?string $modelLabel = 'preço';

    protected static ?string $pluralModelLabel = 'preços';

    protected static ?string $recordTitleAttribute = 'sku';

    public static function form(Schema $schema): Schema
    {
        return ProviderPriceForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ProviderPricesTable::configure($table);
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /**
     * A price referenced by recorded costs can never be deleted (decision 40). The model enforces it too.
     */
    public static function canDelete(Model $record): bool
    {
        return $record instanceof ProviderPrice && ! $record->isInUse();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProviderPrices::route('/'),
            'create' => CreateProviderPrice::route('/create'),
        ];
    }
}
