<?php

declare(strict_types=1);

namespace App\Filament\Resources\Characters\RelationManagers;

use App\Domain\Characters\CharacterImageException;
use App\Domain\Characters\CharacterImages;
use App\Enums\CharacterImageRole;
use App\Enums\CharacterKind;
use App\Models\Character;
use App\Models\CharacterImage;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Reference images of a `reference` character (decision 100), grouped by role: upload (several at once), «Aprovar»
 * (un-approves the other image of the role), label edit and «Excluir». Every rule lives in {@see CharacterImages}.
 * Shown only for `reference` characters.
 */
final class ImagesRelationManager extends RelationManager
{
    protected static string $relationship = 'images';

    protected static ?string $title = 'Imagens de referência';

    /** Files per upload. */
    public const int MAX_FILES = 10;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Character && $ownerRecord->kind === CharacterKind::Reference;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('imagem')
            ->pluralModelLabel('imagens')
            ->recordTitleAttribute('label')
            ->defaultGroup(
                Group::make('role')
                    ->label('Papel')
                    ->getTitleFromRecordUsing(fn (CharacterImage $record): string => $record->role->label()),
            )
            ->defaultSort('created_at')
            ->columns([
                ImageColumn::make('preview')
                    ->label('Imagem')
                    ->state(fn (CharacterImage $record): string => $record->url)
                    ->imageHeight(72)
                    ->extraImgAttributes(['loading' => 'lazy', 'style' => 'object-fit: contain']),
                TextColumn::make('role')
                    ->label('Papel')
                    ->formatStateUsing(fn (CharacterImageRole $state): string => $state->label()),
                TextColumn::make('approved')
                    ->label('Situação')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Aprovada' : 'Opção')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                TextColumn::make('label')
                    ->label('Rótulo')
                    ->placeholder('—'),
                TextColumn::make('dimensions')
                    ->label('Tamanho')
                    ->state(fn (CharacterImage $record): string => "{$record->width}×{$record->height}"),
                TextColumn::make('mime')
                    ->label('Formato')
                    ->formatStateUsing(fn (string $state): string => strtoupper(str_replace('image/', '', $state))),
            ])
            ->headerActions([
                Action::make('upload')
                    ->label('Enviar imagens')
                    ->icon(Heroicon::OutlinedArrowUpTray)
                    ->modalHeading('Enviar imagens de referência')
                    ->modalSubmitActionLabel('Enviar')
                    ->schema([
                        Select::make('role')
                            ->label('Papel')
                            ->options(CharacterImageRole::options())
                            ->required(),
                        FileUpload::make('files')
                            ->label('Imagens')
                            ->helperText(sprintf(
                                'PNG, JPEG ou WebP, até %d arquivos de até %d MB cada. Imagem repetida (mesmo conteúdo) não entra duas vezes.',
                                self::MAX_FILES,
                                intdiv(CharacterImages::MAX_BYTES, 1_048_576),
                            ))
                            ->multiple()
                            ->maxFiles(self::MAX_FILES)
                            ->storeFiles(false)
                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                            ->maxSize(intdiv(CharacterImages::MAX_BYTES, 1024))
                            ->required(),
                        TextInput::make('label')
                            ->label('Rótulo')
                            ->helperText('Opcional, ex.: «folha 2». Vale para todas as imagens deste envio.')
                            ->maxLength(255),
                    ])
                    ->action(function (array $data, CharacterImages $images): void {
                        $this->upload($data, $images);
                    }),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label('Aprovar')
                    ->icon(Heroicon::OutlinedCheckBadge)
                    ->color('success')
                    ->visible(fn (CharacterImage $record): bool => ! $record->approved)
                    ->requiresConfirmation()
                    ->modalDescription(fn (CharacterImage $record): string => sprintf(
                        'Esta imagem passa a ser a «%s» aprovada; a aprovada até agora vira opção (histórico).',
                        $record->role->label(),
                    ))
                    ->action(function (CharacterImage $record, CharacterImages $images): void {
                        $images->approve($record);

                        Notification::make()->success()->title('Imagem aprovada')->send();
                    }),
                EditAction::make()
                    ->label('Editar rótulo')
                    ->modalHeading('Editar rótulo')
                    ->schema([
                        TextInput::make('label')
                            ->label('Rótulo')
                            ->maxLength(255),
                    ]),
                Action::make('delete')
                    ->label('Excluir')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Excluir imagem')
                    ->modalDescription('O arquivo é apagado do disco. Esta ação não pode ser desfeita.')
                    ->action(function (CharacterImage $record, CharacterImages $images): void {
                        try {
                            $images->delete($record);
                        } catch (CharacterImageException $exception) {
                            Notification::make()->danger()->title('Imagem não excluída')->body(e($exception->getMessage()))->send();

                            return;
                        }

                        Notification::make()->success()->title('Imagem excluída')->send();
                    }),
            ]);
    }

    /**
     * Adds every uploaded file through {@see CharacterImages::add()} and discards the temporary uploads.
     *
     * @param  array<string, mixed>  $data
     */
    private function upload(array $data, CharacterImages $images): void
    {
        /** @var Character $character */
        $character = $this->getOwnerRecord();
        $role = CharacterImageRole::from((string) $data['role']);
        $label = is_string($data['label'] ?? null) ? $data['label'] : null;
        $added = 0;
        $repeated = 0;
        $refused = [];

        foreach (Arr::wrap($data['files'] ?? []) as $file) {
            if (! $file instanceof TemporaryUploadedFile) {
                continue;
            }

            try {
                $image = $images->add($character, $role, (string) $file->get(), $label);

                if ($image->wasRecentlyCreated) {
                    $added++;
                } elseif ($image->role !== $role) {
                    // The same bytes are already another role of this character: nothing was added.
                    $refused[] = e(sprintf(
                        '%s: já está no personagem como «%s».',
                        $file->getClientOriginalName(),
                        $image->role->label(),
                    ));
                } else {
                    $repeated++;
                }
            } catch (CharacterImageException $exception) {
                $refused[] = e($file->getClientOriginalName()).': '.e($exception->getMessage());
            } finally {
                $file->delete();
            }
        }

        $lines = [sprintf('%d imagem(ns) adicionada(s).', $added)];
        if ($repeated > 0) {
            $lines[] = sprintf('%d já estava(m) no personagem e não foi(ram) duplicada(s).', $repeated);
        }
        $lines = [...$lines, ...$refused];

        $notification = Notification::make()->body(implode('<br>', $lines));

        if ($refused === []) {
            $notification->success()->title('Imagens enviadas');
        } else {
            $notification->warning()->title('Envio com problemas');
        }

        $notification->send();
    }
}
