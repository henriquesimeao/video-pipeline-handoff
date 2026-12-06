<?php

declare(strict_types=1);

namespace App\Filament\Resources\Characters\RelationManagers;

use App\Domain\Characters\CharacterClipException;
use App\Domain\Characters\CharacterClips;
use App\Enums\CharacterClipSource;
use App\Enums\CharacterKind;
use App\Models\Character;
use App\Models\CharacterClip;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Clip bank of a `reference` character (decision 104): upload (several at once; each file is probed by the render
 * service), `<video>` preview through the authenticated media route, codes (the character's expression and gesture
 * codes), label, «Reutilizável», and delete. Every rule lives in {@see CharacterClips}. Shown only for `reference`
 * characters.
 *
 * The panel accepts files up to {@see MAX_UPLOAD_MB} MB (the PHP and nginx upload limits of the stack); bigger clips,
 * up to {@see CharacterClips::MAX_BYTES}, go through `pipeline:character-clips-import`.
 */
final class ClipsRelationManager extends RelationManager
{
    protected static string $relationship = 'clips';

    protected static ?string $title = 'Clipes';

    /** Files per upload. */
    public const int MAX_FILES = 10;

    /** Largest file of a panel upload (below php.ini `upload_max_filesize` and nginx `client_max_body_size`, T18f L6). */
    public const int MAX_UPLOAD_MB = 60;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Character && $ownerRecord->kind === CharacterKind::Reference;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('clipe')
            ->pluralModelLabel('clipes')
            ->recordTitleAttribute('label')
            ->defaultSort('created_at')
            ->columns([
                TextColumn::make('preview')
                    ->label('Clipe')
                    ->state(fn (CharacterClip $record): HtmlString => new HtmlString(sprintf(
                        '<video controls muted preload="none" style="max-width: 12rem; max-height: 7rem; border-radius: 0.25rem" src="%s"></video>',
                        e($record->url),
                    ))),
                TextColumn::make('label')
                    ->label('Rótulo')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('codes')
                    ->label('Códigos')
                    ->state(fn (CharacterClip $record): array => $record->normalisedCodes())
                    ->badge()
                    ->placeholder('—'),
                TextColumn::make('reusable')
                    ->label('Reutilizável')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Sim' : 'Não')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                TextColumn::make('duration_ms')
                    ->label('Duração')
                    ->formatStateUsing(fn (int $state): string => number_format($state / 1000, 1, ',', '.').' s'),
                TextColumn::make('dimensions')
                    ->label('Tamanho')
                    ->state(fn (CharacterClip $record): string => sprintf(
                        '%d×%d · %s fps · %d quadros%s',
                        $record->width,
                        $record->height,
                        rtrim(rtrim(number_format($record->fpsValue(), 3, ',', ''), '0'), ','),
                        $record->frames,
                        self::sizeLabel($record),
                    )),
                TextColumn::make('source')
                    ->label('Origem')
                    ->formatStateUsing(fn (CharacterClipSource $state): string => $state->label()),
            ])
            ->headerActions([
                Action::make('upload')
                    ->label('Enviar clipes')
                    ->icon(Heroicon::OutlinedArrowUpTray)
                    ->modalHeading('Enviar clipes do personagem')
                    ->modalSubmitActionLabel('Enviar')
                    ->schema([
                        FileUpload::make('files')
                            ->label('Clipes')
                            ->helperText(sprintf(
                                'MP4, MOV ou WebM, até %d arquivos de até %d MB cada (maiores: use pipeline:character-clips-import). '
                                .'Clipe repetido (mesmo conteúdo) não entra duas vezes. A duração e o tamanho são lidos pelo renderer.',
                                self::MAX_FILES,
                                self::MAX_UPLOAD_MB,
                            ))
                            ->multiple()
                            ->maxFiles(self::MAX_FILES)
                            ->storeFiles(false)
                            ->acceptedFileTypes(array_values(CharacterClips::TYPES))
                            ->maxSize(self::MAX_UPLOAD_MB * 1024)
                            ->required(),
                        $this->codesField(),
                        TextInput::make('label')
                            ->label('Rótulo')
                            ->helperText('Opcional. Vazio: o nome do arquivo. Vale para todos os clipes deste envio.')
                            ->maxLength(255),
                        Toggle::make('reusable')
                            ->label('Reutilizável')
                            ->helperText('Entra na escolha automática das cenas de personagem.')
                            ->default(true),
                    ])
                    ->action(function (array $data, CharacterClips $clips): void {
                        $this->upload($data, $clips);
                    }),
            ])
            ->recordActions([
                Action::make('editClip')
                    ->label('Editar')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->modalHeading('Editar clipe')
                    ->fillForm(fn (CharacterClip $record): array => [
                        'codes' => $record->normalisedCodes(),
                        'label' => $record->label,
                        'reusable' => $record->reusable,
                    ])
                    ->schema([
                        $this->codesField(),
                        TextInput::make('label')->label('Rótulo')->maxLength(255),
                        Toggle::make('reusable')->label('Reutilizável'),
                    ])
                    ->action(function (CharacterClip $record, array $data, CharacterClips $clips): void {
                        try {
                            $clips->update($record, Arr::wrap($data['codes'] ?? []), is_string($data['label'] ?? null) ? $data['label'] : null, (bool) ($data['reusable'] ?? false));
                        } catch (CharacterClipException $exception) {
                            Notification::make()->danger()->title('Clipe não alterado')->body(e($exception->getMessage()))->send();

                            return;
                        }

                        Notification::make()->success()->title('Clipe alterado')->send();
                    }),
                Action::make('deleteClip')
                    ->label('Excluir')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Excluir clipe')
                    ->modalDescription('O clipe sai do banco. O arquivo só é apagado do disco quando nenhum vídeo o usa.')
                    ->action(function (CharacterClip $record, CharacterClips $clips): void {
                        $clips->delete($record);

                        Notification::make()->success()->title('Clipe excluído')->send();
                    }),
            ]);
    }

    private function codesField(): Select
    {
        return Select::make('codes')
            ->label('Códigos')
            ->helperText('Expressões e gestos do personagem que o clipe mostra. Uma cena usa o clipe só se ele tiver todos os códigos dela.')
            ->multiple()
            ->options(function (): array {
                /** @var Character $character */
                $character = $this->getOwnerRecord();
                $options = [];

                foreach ($character->expressionDescriptions() as $code => $description) {
                    $options[$code] = $description === '' ? $code : "{$code} — {$description}";
                }

                return $options;
            });
    }

    /**
     * Adds every uploaded file through {@see CharacterClips::add()} and discards the temporary uploads.
     *
     * @param  array<string, mixed>  $data
     */
    private function upload(array $data, CharacterClips $clips): void
    {
        /** @var Character $character */
        $character = $this->getOwnerRecord();
        $label = is_string($data['label'] ?? null) && trim($data['label']) !== '' ? $data['label'] : null;
        $codes = Arr::wrap($data['codes'] ?? []);
        $reusable = (bool) ($data['reusable'] ?? true);
        $added = 0;
        $repeated = 0;
        $refused = [];
        // One staging folder per upload, removed at the end; the daily cleanup removes what a crash leaves behind.
        $staging = sprintf('characters/%s/clips-staging-%s', $character->getKey(), Str::lower((string) Str::ulid()));

        try {
            foreach (Arr::wrap($data['files'] ?? []) as $file) {
                if (! $file instanceof TemporaryUploadedFile) {
                    continue;
                }

                $name = $file->getClientOriginalName();

                try {
                    $clip = $clips->add(
                        $character,
                        (string) $file->getRealPath(),
                        $name,
                        $codes,
                        $label ?? pathinfo($name, PATHINFO_FILENAME),
                        $reusable,
                        stagingDirectory: $staging,
                    );

                    $clip->wasRecentlyCreated ? $added++ : $repeated++;
                } catch (CharacterClipException $exception) {
                    $refused[] = e($name).': '.e($exception->getMessage());
                } finally {
                    $file->delete();
                }
            }
        } finally {
            CharacterClips::disk()->deleteDirectory($staging);
        }

        $lines = [sprintf('%d clipe(s) adicionado(s).', $added)];
        if ($repeated > 0) {
            $lines[] = sprintf('%d já estava(m) no banco e não foi(ram) duplicado(s).', $repeated);
        }

        $notification = Notification::make()->body(implode('<br>', [...$lines, ...$refused]));

        if ($refused === []) {
            $notification->success()->title('Clipes enviados');
        } else {
            $notification->warning()->title('Envio com problemas');
        }

        $notification->send();
    }

    private static function sizeLabel(CharacterClip $clip): string
    {
        /** @var mixed $meta */
        $meta = $clip->getAttribute('meta');
        $bytes = is_array($meta) ? ($meta['bytes'] ?? null) : null;

        return is_int($bytes) ? ' · '.number_format($bytes / 1_048_576, 1, ',', '.').' MB' : '';
    }
}
