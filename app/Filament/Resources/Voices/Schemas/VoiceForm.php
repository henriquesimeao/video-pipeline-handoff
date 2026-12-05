<?php

declare(strict_types=1);

namespace App\Filament\Resources\Voices\Schemas;

use App\Filament\Forms\JsonEditor;
use App\Filament\Support\Language;
use App\Models\Voice;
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
                        Select::make('model_id')
                            ->label('Modelo')
                            ->helperText('Modelo da ElevenLabs (capacidades em config/pipeline.php; decisão 50).')
                            ->options(fn (?Voice $record): array => self::modelOptions($record?->model_id))
                            ->in(fn (?Voice $record): array => array_keys(self::modelOptions($record?->model_id)))
                            ->selectablePlaceholder(false)
                            ->required(),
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

    /**
     * Models of `config('pipeline.elevenlabs.models')`, plus the voice's current model when it is not there
     * (labelled so it can be kept or changed). Model ids may contain dots, so the map is read by key.
     *
     * @return array<string, string>
     */
    public static function modelOptions(?string $current = null): array
    {
        $models = config('pipeline.elevenlabs.models');
        $options = [];

        foreach (is_array($models) ? array_keys($models) : [] as $modelId) {
            $options[(string) $modelId] = (string) $modelId;
        }

        if ($current !== null && $current !== '' && ! array_key_exists($current, $options)) {
            $options[$current] = "{$current} (fora do config)";
        }

        return $options;
    }
}
