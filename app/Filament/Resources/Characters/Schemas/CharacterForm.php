<?php

declare(strict_types=1);

namespace App\Filament\Resources\Characters\Schemas;

use App\Models\Character;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * The `poses` JSON column (`{"poses": [...], "mouths": [...]}`, see {@see Character}) is edited as two fields.
 */
final class CharacterForm
{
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
                        Textarea::make('bible')
                            ->label('Bíblia do personagem')
                            ->helperText('Personalidade, jeito de falar, bordões.')
                            ->required()
                            ->rows(6)
                            ->columnSpanFull(),
                    ]),
                Section::make('Sprites')
                    ->columns(2)
                    ->columnSpanFull()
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
            ]);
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
