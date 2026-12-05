<?php

declare(strict_types=1);

namespace App\Filament\Resources\Channels\Pages;

use App\Filament\Actions\SafeForceDeleteAction;
use App\Filament\Resources\Channels\ChannelResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;

final class EditChannel extends EditRecord
{
    protected static string $resource = ChannelResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
            RestoreAction::make(),
            SafeForceDeleteAction::make()
                ->failureNotificationBody('O canal ainda tem templates ou roteiros (inclusive excluídos). Ele continua na lista de excluídos.'),
        ];
    }
}
