<?php

declare(strict_types=1);

namespace App\Filament\Resources\Channels\Schemas;

use App\Domain\Channels\ChannelAudioStyle;
use App\Enums\CharacterKind;
use App\Enums\Renderer;
use App\Filament\Forms\JsonEditor;
use App\Filament\Support\Language;
use App\Filament\Support\TrashedSelection;
use App\Models\Channel;
use App\Models\Character;
use App\Models\Voice;
use App\Rules\NotTrashed;
use App\Rules\UniqueIncludingTrashed;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Str;
use stdClass;

final class ChannelForm
{
    public const string TRASHED_VOICE_MESSAGE = 'A voz deste canal foi excluída — restaure-a em Vozes ou escolha outra voz.';

    public const string TRASHED_VOICE_HINT = 'Voz excluída: restaure-a em Vozes ou escolha outra.';

    public const string TRASHED_CHARACTER_MESSAGE = 'O personagem deste canal foi excluído — restaure-o em Personagens, escolha outro ou selecione «Sem personagem».';

    public const string TRASHED_CHARACTER_HINT = 'Personagem excluído: restaure-o em Personagens, escolha outro ou «Sem personagem».';

    public const string CHARACTER_NOT_READY_HINT = 'O personagem %s ainda não tem folha e cenário aprovados: aprove-os em Personagens antes de produzir.';

    /** Form state key of the «Áudio» section; saved into `style.audio` by {@see withAudioStyle()}. */
    public const string AUDIO_STATE = 'audio_style';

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
                            // Any active voice passes `in`, so a voice taken by another channel gets the specific
                            // message below instead of the generic one (review L4).
                            ->in(fn (?Channel $record): array => self::selectableKeys(Voice::query(), $record?->voice_id))
                            ->searchable()
                            ->required()
                            ->live()
                            ->hint(fn (mixed $state): ?string => TrashedSelection::isTrashed(Voice::withTrashed(), $state)
                                ? self::TRASHED_VOICE_HINT
                                : null)
                            ->hintIcon(fn (mixed $state): ?Heroicon => TrashedSelection::isTrashed(Voice::withTrashed(), $state)
                                ? Heroicon::ExclamationTriangle
                                : null)
                            ->hintColor('danger')
                            ->rule(new NotTrashed(Voice::withTrashed(), self::TRASHED_VOICE_MESSAGE))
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
                            ->options(fn (?Channel $record): array => self::characterOptions($record))
                            ->searchable()
                            ->live()
                            ->hint(fn (mixed $state): ?string => self::characterHint($state))
                            ->hintIcon(fn (mixed $state): ?Heroicon => self::characterHint($state) !== null
                                ? Heroicon::ExclamationTriangle
                                : null)
                            ->hintColor(fn (mixed $state): string => TrashedSelection::isTrashed(Character::withTrashed(), $state)
                                ? 'danger'
                                : 'warning')
                            ->rule(new NotTrashed(Character::withTrashed(), self::TRASHED_CHARACTER_MESSAGE)),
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
                Section::make('Áudio')
                    ->description('Pausas da narração completa (decisão 55), gravadas em «style.audio». As legendas vão só como arquivo SRT para o YouTube, nunca queimadas no vídeo (decisão 82).')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        self::pauseInput('pause_between_scenes_ms', 'Pausa entre cenas', ChannelAudioStyle::DEFAULT_PAUSE_BETWEEN_SCENES_MS),
                        self::pauseInput('pause_section_change_ms', 'Pausa na troca de seção', ChannelAudioStyle::DEFAULT_PAUSE_SECTION_CHANGE_MS),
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
                            ->helperText('Cores, fontes e logo. As chaves de «audio» vêm da seção Áudio, que prevalece sobre este JSON.'),
                        TextInput::make('youtube_channel_ref')
                            ->label('Canal do YouTube')
                            ->helperText('Conta ou canal de destino (opcional).')
                            ->maxLength(255),
                    ]),
            ]);
    }

    /**
     * Voices not used by any other channel, soft-deleted channels included (decisions 28 and 39), plus the edited
     * channel's own voice when it is soft-deleted, labelled "(excluído)" (decision 44).
     *
     * @return array<string, string>
     */
    public static function availableVoiceOptions(?Channel $record): array
    {
        $options = Voice::query()
            ->whereDoesntHave('channel', function (Builder $channel) use ($record): void {
                $channel->withoutGlobalScope(SoftDeletingScope::class);

                if ($record?->exists) {
                    $channel->whereKeyNot($record->getKey());
                }
            })
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Voice $voice): array => [$voice->getKey() => self::voiceLabel($voice)])
            ->all();

        return TrashedSelection::withCurrent($options, Voice::withTrashed(), $record?->voice_id, self::voiceLabel(...));
    }

    /**
     * Hint of the character select: trashed (decision 44), or a `reference` character without approved sheet and
     * set (decision 100; informative only, saving is allowed).
     */
    public static function characterHint(mixed $state): ?string
    {
        if (! is_string($state) || $state === '') {
            return null;
        }

        $character = Character::withTrashed()->find($state);

        if ($character === null) {
            return null;
        }

        if ($character->trashed()) {
            return self::TRASHED_CHARACTER_HINT;
        }

        if ($character->kind === CharacterKind::Reference && ! $character->isReady()) {
            return sprintf(self::CHARACTER_NOT_READY_HINT, $character->name);
        }

        return null;
    }

    /**
     * Active characters, plus the edited channel's own character when it is soft-deleted (decision 44).
     *
     * @return array<string, string>
     */
    public static function characterOptions(?Channel $record): array
    {
        $options = Character::query()->orderBy('name')->pluck('name', 'id')->all();

        return TrashedSelection::withCurrent(
            $options,
            Character::withTrashed(),
            $record?->character_id,
            fn (Character $character): string => $character->name,
        );
    }

    /**
     * Keys accepted by a select's `in` rule: every active record plus the one the edited record points to
     * (which may be trashed; {@see NotTrashed} then gives the clear message).
     *
     * @param  Builder<covariant Model>  $active
     * @return list<string>
     */
    private static function selectableKeys(Builder $active, ?string $currentKey): array
    {
        $keys = $active->pluck($active->getModel()->getKeyName())->map(fn (mixed $key): string => (string) $key)->all();

        if ($currentKey !== null && $currentKey !== '') {
            $keys[] = $currentKey;
        }

        return array_values(array_unique($keys));
    }

    private static function voiceLabel(Voice $voice): string
    {
        return "{$voice->name} ({$voice->language})";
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

    private static function pauseInput(string $key, string $label, int $default): TextInput
    {
        return TextInput::make(self::AUDIO_STATE.'.'.$key)
            ->label($label)
            ->suffix('ms')
            ->integer()
            ->minValue(0)
            ->maxValue(ChannelAudioStyle::MAX_PAUSE_MS)
            ->default($default)
            ->required();
    }

    /**
     * State of the «Áudio» section for an existing channel (defaults for missing or invalid values).
     *
     * @return array{pause_between_scenes_ms: int, pause_section_change_ms: int}
     */
    public static function audioState(Channel $channel): array
    {
        $style = $channel->audioStyle();

        return [
            'pause_between_scenes_ms' => $style->pauseBetweenScenesMs,
            'pause_section_change_ms' => $style->pauseSectionChangeMs,
        ];
    }

    /**
     * Moves the «Áudio» fields into `style.audio`, keeping every other key of `style` and of `style.audio`.
     * `style` arrives decoded with objects ({@see JsonEditor::toValue()}), so `{}` values survive.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withAudioStyle(array $data): array
    {
        $fields = is_array($data[self::AUDIO_STATE] ?? null) ? $data[self::AUDIO_STATE] : [];
        unset($data[self::AUDIO_STATE]);

        $style = ($data['style'] ?? null) instanceof stdClass ? $data['style'] : new stdClass;
        $audio = ($style->audio ?? null) instanceof stdClass ? $style->audio : new stdClass;

        $audio->pause_between_scenes_ms = (int) ($fields['pause_between_scenes_ms'] ?? ChannelAudioStyle::DEFAULT_PAUSE_BETWEEN_SCENES_MS);
        $audio->pause_section_change_ms = (int) ($fields['pause_section_change_ms'] ?? ChannelAudioStyle::DEFAULT_PAUSE_SECTION_CHANGE_MS);

        $style->audio = $audio;
        $data['style'] = $style;

        return $data;
    }
}
