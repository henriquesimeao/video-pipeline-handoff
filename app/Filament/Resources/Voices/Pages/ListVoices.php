<?php

declare(strict_types=1);

namespace App\Filament\Resources\Voices\Pages;

use App\Filament\Resources\Voices\VoiceResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListVoices extends ListRecords
{
    protected static string $resource = VoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
