<?php

declare(strict_types=1);

namespace App\Filament\Resources\Scripts\Schemas;

use App\Enums\ScriptFormat;
use App\Filament\Support\TrashedLabel;
use App\Models\Channel;
use App\Models\Script;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;

/**
 * Header of the script view page. The details of the selected revision are in {@see ScriptRevisionDetails}.
 */
final class ScriptInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Roteiro')
                    ->columnSpanFull()
                    ->columns(3)
                    ->schema([
                        TextEntry::make('title')
                            ->label('Título')
                            ->columnSpan(2),
                        TextEntry::make('channel_name')
                            ->label('Canal')
                            ->state(fn (Script $record): ?string => TrashedLabel::for(
                                Channel::withTrashed()->find($record->channel_id),
                                'name',
                            )),
                        TextEntry::make('format')
                            ->label('Formato')
                            ->badge()
                            ->formatStateUsing(fn (ScriptFormat $state): string => $state->label()),
                        TextEntry::make('current_revision')
                            ->label('Revisão atual'),
                        // The Claude skill sends this id back as `script_id` to import a new revision.
                        TextEntry::make('id')
                            ->label('ID do roteiro (script_id)')
                            ->fontFamily(FontFamily::Mono)
                            ->copyable()
                            ->copyMessage('ID do roteiro copiado')
                            ->icon('heroicon-m-clipboard-document')
                            ->iconPosition('after')
                            ->helperText('Envie como «script_id», com «revision» = revisão atual + 1, para importar uma nova revisão.'),
                    ]),
            ]);
    }
}
