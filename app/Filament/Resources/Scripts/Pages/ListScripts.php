<?php

declare(strict_types=1);

namespace App\Filament\Resources\Scripts\Pages;

use App\Filament\Pages\ImportScript;
use App\Filament\Resources\Scripts\ScriptResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

final class ListScripts extends ListRecords
{
    protected static string $resource = ScriptResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('import')
                ->label('Importar roteiro')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->url(ImportScript::getUrl()),
        ];
    }
}
