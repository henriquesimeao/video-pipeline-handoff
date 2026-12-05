<?php

declare(strict_types=1);

namespace App\Filament\Resources\Channels\Schemas;

use App\Enums\Renderer;
use App\Filament\Forms\JsonEditor;
use App\Filament\Support\Language;
use App\Models\Channel;
use App\Models\Character;
use App\Models\Voice;
use App\Rules\UniqueIncludingTrashed;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Str;

final class ChannelForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Identidade')
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('name')
                            ->label('Nome')
                            ->required()
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set, ?string $old, ?string $state, string $operation): void {
                                // Fill the slug on create, unless the user already typed one of their own.
                                if ($operation !== 'create' || (($get('slug') ?? '') !== Str::slug((string) $old))) {
                                    return;
                                }

                                $set('slug', Str::slug((string) $state));
                            }),
                        TextInput::make('slug')
                            ->label('Slug')
                            ->required()
                            ->maxLength(255)
                            ->regex('/^[a-z0-9-]+$/')
                            ->validationMessages([
                                'regex' => 'Use só letras minúsculas, números e hífen.',
                            ])
                            ->rule(fn (?Channel $record): UniqueIncludingTrashed => new UniqueIncludingTrashed(
                                scope: Channel::withTrashed(),
                                column: 'slug',
                                ignore: $record,
                                message: 'Já existe um canal com este slug.',
                                trashedMessage: 'Já existe um canal excluído com este slug — restaure-o na lista de excluídos.',
                            )),
                        Language::input(),
                    ]),
                Section::make('Voz e personagem')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        Select::make('voice_id')
                            ->label('Voz')
                            ->helperText('Cada voz pertence a um único canal. Só aparecem vozes livres.')
                            ->options(fn (?Channel $record): array => self::availableVoiceOptions($record))
                            ->searchable()
                            ->required()
                            ->rule(fn (?Channel $record): UniqueIncludingTrashed => new UniqueIncludingTrashed(
                                scope: Channel::withTrashed(),
                                column: 'voice_id',
                                ignore: $record,
                                message: 'Esta voz já é usada por outro canal.',
                                trashedMessage: 'Esta voz é usada por um canal excluído — restaure o canal na lista de excluídos ou escolha outra voz.',
                            )),
                        Select::make('character_id')
                            ->label('Personagem')
                            ->placeholder('Sem personagem')
                            ->options(fn (): array => Character::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->searchable(),
                    ]),
                Section::make('Produção')
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        Select::make('default_renderer')
                            ->label('Renderizador padrão')
                            ->options(self::rendererOptions())
                            ->default(Renderer::HyperFrames->value)
                            ->selectablePlaceholder(false)
                            ->required(),
                        self::budgetInput('budget_long_usd', 'Orçamento por vídeo longo'),
                        self::budgetInput('budget_short_usd', 'Orçamento por Short'),
                    ]),
                Section::make('Conteúdo')
                    ->columnSpanFull()
                    ->schema([
                        Textarea::make('bible')
                            ->label('Bíblia do canal')
                            ->helperText('Tom, público e regras do canal.')
                            ->required()
                            ->rows(8),
                        JsonEditor::make('style')
                            ->label('Estilo (JSON)')
                            ->helperText('Cores, fontes e logo.'),
                        TextInput::make('youtube_channel_ref')
                            ->label('Canal do YouTube')
                            ->helperText('Conta ou canal de destino (opcional).')
                            ->maxLength(255),
                    ]),
            ]);
    }

    /**
     * Voices not used by any other channel, soft-deleted channels included (decisions 28 and 39).
     *
     * @return array<string, string>
     */
    public static function availableVoiceOptions(?Channel $record): array
    {
        return Voice::query()
            ->whereDoesntHave('channel', function (Builder $channel) use ($record): void {
                $channel->withoutGlobalScope(SoftDeletingScope::class);

                if ($record?->exists) {
                    $channel->whereKeyNot($record->getKey());
                }
            })
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Voice $voice): array => [$voice->getKey() => "{$voice->name} ({$voice->language})"])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private static function rendererOptions(): array
    {
        $options = [];

        foreach (Renderer::cases() as $renderer) {
            $options[$renderer->value] = $renderer->label();
        }

        return $options;
    }

    private static function budgetInput(string $column, string $label): TextInput
    {
        return TextInput::make($column)
            ->label($label)
            ->prefix('US$')
            ->numeric()
            ->inputMode('decimal')
            ->step('0.01')
            ->minValue(0)
            ->maxValue(999999.99)
            ->rule('decimal:0,2')
            ->required();
    }
}
