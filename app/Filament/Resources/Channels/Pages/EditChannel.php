<?php

declare(strict_types=1);

namespace App\Filament\Resources\Channels\Pages;

use App\Filament\Actions\SafeForceDeleteAction;
use App\Filament\Resources\Channels\ChannelResource;
use App\Filament\Resources\Channels\Schemas\ChannelForm;
use App\Models\Channel;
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

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Channel $channel */
        $channel = $this->getRecord();
        $data[ChannelForm::AUDIO_STATE] = ChannelForm::audioState($channel);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return ChannelForm::withAudioStyle($data);
    }
}
