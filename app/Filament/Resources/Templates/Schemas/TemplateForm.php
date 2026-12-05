<?php

declare(strict_types=1);

namespace App\Filament\Resources\Templates\Schemas;

use App\Filament\Forms\JsonEditor;
use App\Filament\Support\TrashedSelection;
use App\Models\Channel;
use App\Models\Template;
use App\Rules\NotTrashed;
use App\Rules\UniqueIncludingTrashed;
use App\Rules\ValidTemplateParamsSchema;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

final class TemplateForm
{
    public const string TRASHED_CHANNEL_MESSAGE = 'O canal deste template foi excluído — restaure-o ou mude o escopo para Global.';

    public const string TRASHED_CHANNEL_HINT = 'Canal excluído: restaure-o ou mude o escopo para Global.';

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
                            ->options(fn (?Template $record): array => self::channelOptions($record))
                            ->searchable()
                            ->live()
                            ->hint(fn (mixed $state): ?string => TrashedSelection::isTrashed(Channel::withTrashed(), $state)
                                ? self::TRASHED_CHANNEL_HINT
                                : null)
                            ->hintIcon(fn (mixed $state): ?Heroicon => TrashedSelection::isTrashed(Channel::withTrashed(), $state)
                                ? Heroicon::ExclamationTriangle
                                : null)
                            ->hintColor('danger')
                            ->rule(new NotTrashed(Channel::withTrashed(), self::TRASHED_CHANNEL_MESSAGE)),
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
                            ->helperText('JSON Schema (draft 2020-12) que valida visual.params das cenas que usam este template. Só referências internas (#, #/… ou #âncora), sem ciclos.')
                            ->rule(new ValidTemplateParamsSchema)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Active channels, plus the edited template's own channel when it is soft-deleted (decision 44).
     *
     * @return array<string, string>
     */
    public static function channelOptions(?Template $record): array
    {
        $options = Channel::query()->orderBy('name')->pluck('name', 'id')->all();

        return TrashedSelection::withCurrent(
            $options,
            Channel::withTrashed(),
            $record?->channel_id,
            fn (Channel $channel): string => $channel->name,
        );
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
