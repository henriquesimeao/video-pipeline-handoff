<?php

declare(strict_types=1);

namespace App\Filament\Resources\Characters\Schemas;

use App\Enums\CharacterKind;
use App\Models\Character;
use Closure;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Character form for both kinds (decision 100). The fields of the kind not selected are hidden, so they are neither
 * validated nor saved: their stored values stay as they were. Changing the kind of a character that already has
 * images asks for a confirmation checkbox.
 *
 * Sprites: the `poses` JSON column (`{"poses": [...], "mouths": [...]}`, see {@see Character}) is edited as two fields.
 * Reference: the bible in markdown (typed or loaded from a `.md` file), the expressions and gestures, and the English
 * prompt suffix. Images are managed in the «Imagens de referência» list of the edit page.
 */
final class CharacterForm
{
    /** Largest `.md` bible accepted by «Carregar .md», in kilobytes (same cap as the field, {@see Character::MAX_BIBLE_BYTES}). */
    public const int MAX_BIBLE_KILOBYTES = Character::MAX_BIBLE_BYTES / 1024;

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Personagem')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('name')
                            ->label('Nome')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                        Radio::make('kind')
                            ->label('Tipo')
                            ->options(self::kindOptions())
                            ->descriptions([
                                CharacterKind::Sprites->value => 'Camadas de sprites com poses e bocas, animadas com Rhubarb.',
                                CharacterKind::Reference->value => 'Folha de personagem e cenário aprovados, retratos, bíblia em markdown.',
                            ])
                            ->default(CharacterKind::Sprites->value)
                            ->in(array_keys(self::kindOptions()))
                            ->required()
                            ->live()
                            ->columnSpanFull(),
                        Checkbox::make('confirm_kind_change')
                            ->label('Confirmo a troca de tipo. As imagens e os campos do outro tipo ficam guardados.')
                            ->visible(fn (Get $get, ?Character $record): bool => self::kindChangeNeedsConfirmation($record, $get('kind')))
                            ->accepted()
                            ->validationMessages([
                                'accepted' => 'Este personagem já tem imagens: confirme a troca de tipo.',
                            ])
                            ->dehydrated(false)
                            ->columnSpanFull(),
                        Textarea::make('bible')
                            ->label(fn (Get $get): string => self::kindOf($get('kind')) === CharacterKind::Reference
                                ? 'Bíblia (markdown)'
                                : 'Bíblia do personagem')
                            ->helperText(fn (Get $get): string => self::kindOf($get('kind')) === CharacterKind::Reference
                                ? 'Quem ele é, aparência, estilo, cenário, regras de continuidade. Aceita markdown.'
                                : 'Personalidade, jeito de falar, bordões.')
                            ->required()
                            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                $error = is_string($value) ? Character::bibleSizeError(strlen($value)) : null;

                                if ($error !== null) {
                                    $fail($error);
                                }
                            })
                            ->rows(fn (Get $get): int => self::kindOf($get('kind')) === CharacterKind::Reference ? 16 : 6)
                            ->columnSpanFull(),
                        FileUpload::make('bible_file')
                            ->label('Carregar .md')
                            ->helperText('Preenche a bíblia com o conteúdo do arquivo (substitui o texto acima). O arquivo não é guardado.')
                            ->storeFiles(false)
                            ->dehydrated(false)
                            ->acceptedFileTypes(['text/markdown', 'text/x-markdown', 'text/plain'])
                            ->maxSize(self::MAX_BIBLE_KILOBYTES)
                            ->live()
                            ->afterStateUpdated(function (mixed $state, Set $set): void {
                                self::loadBible($state, $set);
                            })
                            ->visible(fn (Get $get): bool => self::kindOf($get('kind')) === CharacterKind::Reference)
                            ->columnSpanFull(),
                    ]),
                Section::make('Sprites')
                    ->columns(2)
                    ->columnSpanFull()
                    ->visible(fn (Get $get): bool => self::kindOf($get('kind')) === CharacterKind::Sprites)
                    ->schema([
                        Select::make('sprite_disk')
                            ->label('Disco')
                            ->options(fn (): array => self::diskOptions())
                            ->default('local')
                            ->required(),
                        TextInput::make('sprite_path')
                            ->label('Pasta das camadas')
                            ->helperText('Caminho relativo dentro do disco, ex.: characters/max.')
                            ->required()
                            ->maxLength(255),
                        TagsInput::make('poses.poses')
                            ->label('Poses')
                            ->helperText('Nomes usados em scenes[].character.pose: letras minúsculas, números e _.')
                            ->placeholder('Nova pose')
                            ->required()
                            ->nestedRecursiveRules(['string', 'regex:/^[a-z0-9_]+$/'])
                            ->validationMessages([
                                'required' => 'Informe pelo menos uma pose.',
                                '*.regex' => 'Cada pose deve ter só letras minúsculas, números e _.',
                            ])
                            ->columnSpanFull(),
                        CheckboxList::make('poses.mouths')
                            ->label('Bocas (Rhubarb)')
                            ->helperText('Formatos de boca desenhados para o personagem.')
                            ->options(array_combine(Character::RHUBARB_MOUTHS, Character::RHUBARB_MOUTHS))
                            ->default(Character::RHUBARB_MOUTHS)
                            ->required()
                            ->columns(9)
                            ->dehydrateStateUsing(fn (mixed $state): array => array_values(
                                array_intersect(Character::RHUBARB_MOUTHS, is_array($state) ? $state : []),
                            ))
                            ->columnSpanFull(),
                    ]),
                Section::make('Referências')
                    ->columnSpanFull()
                    ->visible(fn (Get $get): bool => self::kindOf($get('kind')) === CharacterKind::Reference)
                    ->schema([
                        Text::make('A folha de personagem, o cenário e os retratos são enviados e aprovados na lista «Imagens de referência», '
                            .'abaixo do formulário, depois de salvar. O personagem fica pronto com uma folha e um cenário aprovados.'),
                        Repeater::make('expressions')
                            ->label('Expressões e gestos')
                            ->helperText('Os roteiros usam estes códigos em scenes[].character.pose e .emotion (maiúsculas ou minúsculas).')
                            ->schema([
                                TextInput::make('code')
                                    ->label('Código')
                                    ->placeholder('E1')
                                    ->required()
                                    ->regex(Character::EXPRESSION_CODE_PATTERN)
                                    ->distinct()
                                    ->validationMessages([
                                        'regex' => 'Use uma letra maiúscula seguida de 1 ou 2 algarismos, ex.: E1, G12.',
                                        'distinct' => 'Código repetido.',
                                    ]),
                                TextInput::make('description')
                                    ->label('Descrição')
                                    ->required()
                                    ->maxLength(Character::EXPRESSION_DESCRIPTION_MAX)
                                    ->columnSpan(3),
                            ])
                            ->columns(4)
                            ->defaultItems(0)
                            ->addActionLabel('Adicionar expressão ou gesto')
                            ->reorderable()
                            ->dehydrateStateUsing(fn (mixed $state): array => self::expressionsFromState($state)),
                        Textarea::make('prompt_suffix')
                            ->label('Final padrão dos prompts')
                            ->helperText('Em inglês: os geradores respondem melhor em inglês. Vai no fim de cada prompt de geração com o personagem.')
                            ->rows(4)
                            ->maxLength(5000),
                    ]),
            ]);
    }

    /**
     * The kind selected in the form (state may be the enum or its value; anything else is `sprites`).
     */
    public static function kindOf(mixed $state): CharacterKind
    {
        if ($state instanceof CharacterKind) {
            return $state;
        }

        return CharacterKind::tryFrom(is_string($state) ? $state : '') ?? CharacterKind::Sprites;
    }

    /**
     * Whether saving needs the «confirm kind change» checkbox: an existing character with images whose kind changed.
     */
    public static function kindChangeNeedsConfirmation(?Character $record, mixed $kindState): bool
    {
        return $record !== null
            && $record->exists
            && self::kindOf($kindState) !== $record->kind
            && $record->images()->exists();
    }

    /**
     * @return array<string, string>
     */
    private static function kindOptions(): array
    {
        $options = [];

        foreach (CharacterKind::cases() as $kind) {
            $options[$kind->value] = $kind->label();
        }

        return $options;
    }

    /**
     * Fills the bible with the uploaded `.md` file (UTF-8 text) and discards the upload.
     */
    private static function loadBible(mixed $state, Set $set): void
    {
        $file = Arr::first(Arr::wrap($state), fn (mixed $item): bool => $item instanceof TemporaryUploadedFile);

        if (! $file instanceof TemporaryUploadedFile) {
            return;
        }

        $extension = strtolower($file->getClientOriginalExtension());
        $text = $file->getSize() <= self::MAX_BIBLE_KILOBYTES * 1024 ? $file->get() : false;
        $file->delete();
        $set('bible_file', null);

        if (! in_array($extension, ['md', 'markdown', 'txt'], true) || ! is_string($text) || ! mb_check_encoding($text, 'UTF-8')) {
            Notification::make()
                ->danger()
                ->title('Arquivo não carregado')
                ->body(sprintf('Envie um arquivo .md em UTF-8 de até %d KB.', self::MAX_BIBLE_KILOBYTES))
                ->send();

            return;
        }

        // A UTF-8 BOM (Windows editors) is not part of the text.
        $set('bible', preg_replace('/^\xEF\xBB\xBF/', '', $text));

        Notification::make()
            ->success()
            ->title('Bíblia carregada do arquivo')
            ->body('Confira o texto e salve.')
            ->send();
    }

    /**
     * Repeater state → `[{code, description}, …]` in order.
     *
     * @return list<array{code: string, description: string}>
     */
    private static function expressionsFromState(mixed $state): array
    {
        $expressions = [];

        foreach (is_array($state) ? $state : [] as $item) {
            if (! is_array($item)) {
                continue;
            }

            $expressions[] = [
                'code' => trim((string) ($item['code'] ?? '')),
                'description' => trim((string) ($item['description'] ?? '')),
            ];
        }

        return $expressions;
    }

    /**
     * @return array<string, string>
     */
    private static function diskOptions(): array
    {
        $disks = array_keys((array) config('filesystems.disks'));

        return array_combine(array_map(strval(...), $disks), array_map(strval(...), $disks));
    }
}
