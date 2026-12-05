<?php

declare(strict_types=1);

namespace App\Filament\Resources\ProviderPrices\Pages;

use App\Filament\Resources\ProviderPrices\ProviderPriceResource;
use Filament\Resources\Pages\CreateRecord;

final class CreateProviderPrice extends CreateRecord
{
    protected static string $resource = ProviderPriceResource::class;
}
