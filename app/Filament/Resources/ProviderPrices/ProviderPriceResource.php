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
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Prices are created, listed and deleted (while unused), never edited (decision 40):
 * to change a price, create a new row with a new `valid_from`.
 */
final class ProviderPriceResource extends Resource
{
    public const string PRICE_IN_USE_MESSAGE = 'Este preço já é usado por custos registrados e não pode ser excluído. Para mudar o preço, crie um novo registro com nova data de vigência.';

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
     * A price referenced by recorded costs can never be deleted (decision 40). Filament 5 authorizes the delete
     * action through this method (not `canDelete()`), so the action is hidden and a call is refused. The model
     * enforces the same rule ({@see ProviderPrice::booted()}).
     */
    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        $response = parent::getDeleteAuthorizationResponse($record);

        if ($response->denied()) {
            return $response;
        }

        if (! $record instanceof ProviderPrice || $record->isInUse()) {
            return Response::deny(self::PRICE_IN_USE_MESSAGE);
        }

        return $response;
    }

    public static function canDelete(Model $record): bool
    {
        return self::getDeleteAuthorizationResponse($record)->allowed();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProviderPrices::route('/'),
            'create' => CreateProviderPrice::route('/create'),
        ];
    }
}
