<?php

declare(strict_types=1);

namespace App\Filament\Resources\Voices\Pages;

use App\Filament\Resources\Voices\VoiceResource;
use Filament\Resources\Pages\CreateRecord;

final class CreateVoice extends CreateRecord
{
    protected static string $resource = VoiceResource::class;
}
