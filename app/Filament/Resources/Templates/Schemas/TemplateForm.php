<?php

declare(strict_types=1);

namespace App\Filament\Resources\Templates\Schemas;

use App\Filament\Forms\JsonEditor;
use App\Models\Channel;
use App\Models\Template;
use App\Rules\UniqueIncludingTrashed;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

final class TemplateForm
{
    private const string DEFAULT_PARAMS_SCHEMA = <<<'JSON'
        {
            "$schema": "https://json-schema.org/draft/2020-12/schema",
            "type": "object",
            "additionalProperties": false,
            "required": [],
            "properties": {}
        }
        JSON;

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Template')
                    ->columns(2)
                    ->columnSpanFull()
                    ->description('Um template de canal com a mesma chave de um template global substitui o global para aquele canal.')
                    ->schema([
                        Select::make('channel_id')
                            ->label('Canal')
                            ->placeholder('Global')
                            ->helperText('Vazio = template global, disponível para todos os canais.')
                            ->options(fn (): array => Channel::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->searchable(),
                        TextInput::make('key')
                            ->label('Chave')
                            ->helperText('Usada em visual.template nos roteiros: letras minúsculas, números e _.')
                            ->required()
                            ->maxLength(255)
                            ->regex('/^[a-z0-9_]+$/')
                            ->validationMessages([
                                'regex' => 'Use só letras minúsculas, números e _.',
                            ])
                            ->rule(fn (Get $get, ?Template $record): UniqueIncludingTrashed => self::uniqueKeyRule(
                                $get('channel_id'),
                                $record,
                            )),
                        JsonEditor::make('params_schema', self::DEFAULT_PARAMS_SCHEMA)
                            ->label('Schema dos parâmetros (JSON Schema)')
                            ->helperText('JSON Schema (draft 2020-12) que valida visual.params das cenas que usam este template.')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * `key` unique among globals, and unique within the same channel (decision 34), soft-deleted rows included.
     */
    private static function uniqueKeyRule(mixed $channelId, ?Template $record): UniqueIncludingTrashed
    {
        $scope = Template::withTrashed();

        if (filled($channelId)) {
            $scope->where('channel_id', $channelId);

            return new UniqueIncludingTrashed(
                scope: $scope,
                column: 'key',
                ignore: $record,
                message: 'Este canal já tem um template com esta chave.',
                trashedMessage: 'Este canal já tem um template excluído com esta chave — restaure-o na lista de excluídos.',
            );
        }

        $scope->whereNull('channel_id');

        return new UniqueIncludingTrashed(
            scope: $scope,
            column: 'key',
            ignore: $record,
            message: 'Já existe um template global com esta chave.',
            trashedMessage: 'Já existe um template global excluído com esta chave — restaure-o na lista de excluídos.',
        );
    }
}
