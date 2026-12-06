<?php

declare(strict_types=1);

namespace App\Filament\Resources\Characters\Schemas;

use App\Enums\CharacterImageRole;
use App\Enums\CharacterKind;
use App\Filament\Resources\Characters\Tables\CharactersTable;
use App\Models\Character;
use App\Models\CharacterImage;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\TextSize;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Character page (decision 100): identity, the bible rendered as markdown (raw HTML stripped, unsafe links dropped),
 * and for `reference` characters the approved sheet and set in large, the approved portraits, the expressions, and the
 * other options in a collapsed «Opções não aprovadas». Images are served by the authenticated media route.
 */
final class CharacterInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Personagem')
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('name')->label('Nome'),
                        TextEntry::make('kind')
                            ->label('Tipo')
                            ->badge()
                            ->formatStateUsing(fn (CharacterKind $state): string => $state->label()),
                        TextEntry::make('ready')
                            ->label('Pronto')
                            ->badge()
                            ->state(fn (Character $record): string => $record->isReady() ? 'Pronto' : 'Incompleto')
                            ->color(fn (string $state): string => $state === 'Pronto' ? 'success' : 'warning')
                            ->helperText(fn (Character $record): ?string => $record->isReady() ? null : CharactersTable::notReadyReason($record)),
                    ]),
                Section::make('Imagens aprovadas')
                    ->columnSpanFull()
                    ->visible(fn (Character $record): bool => $record->kind === CharacterKind::Reference)
                    ->schema([
                        Grid::make(2)->schema([
                            self::approvedImageEntry(CharacterImageRole::Sheet, 420),
                            self::approvedImageEntry(CharacterImageRole::Set, 420),
                            self::approvedImageEntry(CharacterImageRole::PortraitSquare, 240),
                            self::approvedImageEntry(CharacterImageRole::PortraitWide, 240),
                        ]),
                    ]),
                Section::make('Opções não aprovadas')
                    ->description('Histórico: estas imagens nunca são usadas.')
                    ->columnSpanFull()
                    ->collapsible()
                    ->collapsed()
                    ->visible(fn (Character $record): bool => $record->kind === CharacterKind::Reference)
                    ->schema(fn (Character $record): array => self::otherOptions($record)),
                Section::make('Bíblia')
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('bible')
                            ->hiddenLabel()
                            ->formatStateUsing(fn (?string $state): HtmlString => self::markdown($state ?? ''))
                            ->extraAttributes(['class' => 'prose dark:prose-invert max-w-none']),
                    ]),
                Section::make('Expressões e gestos')
                    ->columnSpanFull()
                    ->visible(fn (Character $record): bool => $record->kind === CharacterKind::Reference)
                    ->schema(fn (Character $record): array => self::expressions($record)),
                Section::make('Final padrão dos prompts')
                    ->columnSpanFull()
                    ->visible(fn (Character $record): bool => $record->kind === CharacterKind::Reference)
                    ->schema([
                        TextEntry::make('prompt_suffix')
                            ->hiddenLabel()
                            ->fontFamily(FontFamily::Mono)
                            ->placeholder('—'),
                    ]),
                Section::make('Sprites')
                    ->columns(3)
                    ->columnSpanFull()
                    ->visible(fn (Character $record): bool => $record->kind === CharacterKind::Sprites)
                    ->schema([
                        TextEntry::make('sprite_disk')->label('Disco')->placeholder('—'),
                        TextEntry::make('sprite_path')->label('Pasta das camadas')->placeholder('—'),
                        TextEntry::make('poses.poses')->label('Poses')->badge()->placeholder('—'),
                    ]),
            ]);
    }

    /**
     * Markdown → HTML for the panel: raw HTML in the source is stripped and unsafe links (`javascript:` etc.) dropped.
     */
    public static function markdown(string $markdown): HtmlString
    {
        return new HtmlString(Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]));
    }

    private static function approvedImageEntry(CharacterImageRole $role, int $height): ImageEntry
    {
        return ImageEntry::make('approved_'.$role->value)
            ->label($role->label())
            ->state(fn (Character $record): ?string => $record->approvedImage($role)?->url)
            ->imageHeight($height)
            ->extraImgAttributes(['alt' => $role->label(), 'loading' => 'lazy', 'style' => 'object-fit: contain; max-width: 100%'])
            ->helperText(fn (Character $record): ?string => self::caption($record->approvedImage($role)))
            ->placeholder($role->isRequired() ? 'Nenhuma aprovada' : '—');
    }

    /**
     * @return list<RepeatableEntry|Text>
     */
    private static function otherOptions(Character $record): array
    {
        $rows = $record->images()
            ->where('approved', false)
            ->orderBy('role')
            ->orderBy('created_at')
            ->get()
            ->map(fn (CharacterImage $image): array => [
                'url' => $image->url,
                'role' => $image->role->label(),
                'caption' => self::caption($image),
            ])
            ->all();

        if ($rows === []) {
            return [Text::make('Nenhuma opção não aprovada.')];
        }

        return [
            RepeatableEntry::make('unapproved_images')
                ->hiddenLabel()
                ->state($rows)
                ->grid(3)
                ->schema([
                    ImageEntry::make('url')
                        ->hiddenLabel()
                        ->imageHeight(160)
                        ->extraImgAttributes(['loading' => 'lazy', 'style' => 'object-fit: contain; max-width: 100%']),
                    TextEntry::make('role')->hiddenLabel()->badge(),
                    TextEntry::make('caption')->hiddenLabel()->size(TextSize::Small)->color('gray'),
                ]),
        ];
    }

    /**
     * @return list<RepeatableEntry|Text>
     */
    private static function expressions(Character $record): array
    {
        $rows = [];
        foreach ($record->expressionDescriptions() as $code => $description) {
            $rows[] = ['code' => $code, 'description' => $description];
        }

        if ($rows === []) {
            return [Text::make('Nenhuma expressão cadastrada.')];
        }

        return [
            RepeatableEntry::make('expressions_list')
                ->hiddenLabel()
                ->state($rows)
                ->table([
                    RepeatableEntry\TableColumn::make('Código')->width('6rem'),
                    RepeatableEntry\TableColumn::make('Expressão ou gesto'),
                ])
                ->schema([
                    TextEntry::make('code')->fontFamily(FontFamily::Mono),
                    TextEntry::make('description')->placeholder('—'),
                ]),
        ];
    }

    /**
     * "folha 2 · 1376×768" (label when there is one, then the size).
     */
    private static function caption(?CharacterImage $image): ?string
    {
        if ($image === null) {
            return null;
        }

        return implode(' · ', array_filter([$image->label, "{$image->width}×{$image->height}"]));
    }
}
