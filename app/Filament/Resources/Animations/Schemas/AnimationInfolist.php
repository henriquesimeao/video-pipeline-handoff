<?php

declare(strict_types=1);

namespace App\Filament\Resources\Animations\Schemas;

use App\Enums\AnimationFormat;
use App\Filament\Resources\Animations\Tables\AnimationsTable;
use App\Filament\Support\TrashedLabel;
use App\Models\Animation;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;

/**
 * Animation page (decision 107): identity, the properties read from the file (size of the canvas, length, frame rate,
 * file size, checksum) and a link to download the file. There is no live preview yet: it needs a JavaScript player the
 * panel does not ship.
 */
final class AnimationInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Animação')
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('name')->label('Nome'),
                        TextEntry::make('key')
                            ->label('Chave')
                            ->fontFamily(FontFamily::Mono)
                            ->copyable()
                            ->copyMessage('Chave copiada'),
                        TextEntry::make('scope')
                            ->label('Escopo')
                            ->badge()
                            ->state(fn (Animation $record): string => TrashedLabel::for($record->channel, 'name') ?? 'Global'),
                        TextEntry::make('loopable')
                            ->label('Repete (loop)')
                            ->badge()
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Sim' : 'Não')
                            ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                        TextEntry::make('license')->label('Licença')->placeholder('—'),
                        TextEntry::make('source_url')
                            ->label('Origem')
                            ->placeholder('—')
                            ->url(fn (Animation $record): ?string => $record->source_url, shouldOpenInNewTab: true),
                        TextEntry::make('tags')->label('Etiquetas')->badge()->placeholder('—'),
                    ]),
                Section::make('Arquivo')
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('format')
                            ->label('Formato')
                            ->formatStateUsing(fn (AnimationFormat $state): string => $state->label()),
                        TextEntry::make('canvas')
                            ->label('Tela')
                            ->state(fn (Animation $record): string => "{$record->width}×{$record->height}"),
                        TextEntry::make('duration')
                            ->label('Duração')
                            ->state(fn (Animation $record): string => AnimationsTable::durationLabel($record)),
                        TextEntry::make('size_bytes')
                            ->label('Tamanho')
                            ->formatStateUsing(fn (int $state): string => AnimationsTable::sizeLabel($state)),
                        TextEntry::make('sha256')->label('SHA-256')->fontFamily(FontFamily::Mono)->copyable(),
                        TextEntry::make('download')
                            ->label('Arquivo')
                            ->state('Baixar o arquivo')
                            ->url(fn (Animation $record): string => $record->download_url, shouldOpenInNewTab: true),
                    ]),
            ]);
    }
}
