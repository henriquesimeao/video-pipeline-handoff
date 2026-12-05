<?php

declare(strict_types=1);

namespace App\Filament\Resources\Channels\Pages;

use App\Filament\Resources\Channels\ChannelResource;
use App\Filament\Resources\Channels\Schemas\ChannelForm;
use Filament\Resources\Pages\CreateRecord;

final class CreateChannel extends CreateRecord
{
    protected static string $resource = ChannelResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return ChannelForm::withAudioStyle($data);
    }
}
