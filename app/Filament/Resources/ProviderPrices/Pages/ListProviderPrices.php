<?php

declare(strict_types=1);

namespace App\Filament\Resources\ProviderPrices\Pages;

use App\Filament\Resources\ProviderPrices\ProviderPriceResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListProviderPrices extends ListRecords
{
    protected static string $resource = ProviderPriceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
