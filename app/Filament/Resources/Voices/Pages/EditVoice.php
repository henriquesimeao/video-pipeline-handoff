<?php

declare(strict_types=1);

namespace App\Filament\Resources\Voices\Pages;

use App\Filament\Actions\SafeForceDeleteAction;
use App\Filament\Resources\Voices\VoiceResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;

final class EditVoice extends EditRecord
{
    protected static string $resource = VoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
            RestoreAction::make(),
            SafeForceDeleteAction::make()
                ->failureNotificationBody('A voz ainda é usada por um canal (inclusive excluído). Ela continua na lista de excluídos.'),
        ];
    }
}
