<?php

declare(strict_types=1);

namespace App\Filament\Resources\Animations\Pages;

use App\Filament\Actions\DeleteAnimationAction;
use App\Filament\Resources\Animations\AnimationResource;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\ViewRecord;

final class ViewAnimation extends ViewRecord
{
    protected static string $resource = AnimationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            DeleteAnimationAction::make(),
            RestoreAction::make(),
        ];
    }
}
