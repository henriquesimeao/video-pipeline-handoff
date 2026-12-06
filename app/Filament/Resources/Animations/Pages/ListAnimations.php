<?php

declare(strict_types=1);

namespace App\Filament\Resources\Animations\Pages;

use App\Filament\Resources\Animations\AnimationResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListAnimations extends ListRecords
{
    protected static string $resource = AnimationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
