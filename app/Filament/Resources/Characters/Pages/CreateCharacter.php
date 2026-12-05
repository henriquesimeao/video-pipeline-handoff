<?php

declare(strict_types=1);

namespace App\Filament\Resources\Characters\Pages;

use App\Filament\Resources\Characters\CharacterResource;
use Filament\Resources\Pages\CreateRecord;

final class CreateCharacter extends CreateRecord
{
    protected static string $resource = CharacterResource::class;
}
