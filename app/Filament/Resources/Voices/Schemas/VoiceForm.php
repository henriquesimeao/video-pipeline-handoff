<?php

declare(strict_types=1);

namespace App\Filament\Resources\Voices\Schemas;

use App\Filament\Forms\JsonEditor;
use App\Filament\Support\Language;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

final class VoiceForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Voz')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('name')
                            ->label('Nome')
                            ->required()
                            ->maxLength(255),
                        Select::make('provider')
                            ->label('Provedor')
                            ->options(['elevenlabs' => 'ElevenLabs'])
                            ->default('elevenlabs')
                            ->selectablePlaceholder(false)
                            ->required(),
                        TextInput::make('provider_voice_id')
                            ->label('ID da voz no provedor')
                            ->helperText('O voice_id da ElevenLabs.')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('model_id')
                            ->label('Modelo')
                            ->helperText('Modelo da ElevenLabs, ex.: eleven_multilingual_v2.')
                            ->required()
                            ->maxLength(255),
                        Language::input(),
                        TextInput::make('pronunciation_dict')
                            ->label('Dicionário de pronúncia')
                            ->helperText('Referência do dicionário de pronúncia (opcional).')
                            ->maxLength(255),
                        JsonEditor::make('settings')
                            ->label('Configurações da voz (JSON)')
                            ->helperText('stability, similarity_boost, style… Fixas para todos os vídeos do canal.')
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
