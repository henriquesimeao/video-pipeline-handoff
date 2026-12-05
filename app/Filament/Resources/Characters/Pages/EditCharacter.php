<?php

declare(strict_types=1);

namespace App\Filament\Resources\Characters\Pages;

use App\Filament\Actions\SafeForceDeleteAction;
use App\Filament\Resources\Characters\CharacterResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;

final class EditCharacter extends EditRecord
{
    protected static string $resource = CharacterResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
            RestoreAction::make(),
            SafeForceDeleteAction::make()
                ->failureNotificationBody('O personagem ainda é usado por um canal (inclusive excluído). Ele continua na lista de excluídos.'),
        ];
    }
}
