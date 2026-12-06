<?php

declare(strict_types=1);

namespace App\Filament\Resources\Animations\Schemas;

use App\Domain\Animations\AnimationFile;
use App\Filament\Support\TrashedSelection;
use App\Models\Animation;
use App\Models\Channel;
use App\Rules\NotTrashed;
use App\Rules\UniqueIncludingTrashed;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Create/edit form of an animation (decision 107): the Lottie JSON or dotLottie file (read when the form is saved, so
 * a bad file shows as an error on the upload field), the `key` the scripts use in `visual.params.animation`, the
 * channel (empty = global; a channel animation replaces the global one with the same key, decision 34), and the
 * metadata. On edit the file is optional: sending one replaces the animation and re-reads its properties.
 */
final class AnimationForm
{
    public const string TRASHED_CHANNEL_MESSAGE = 'O canal desta animação foi excluído — restaure-o ou mude o escopo para Global.';

    public const string TRASHED_CHANNEL_HINT = 'Canal excluído: restaure-o ou mude o escopo para Global.';

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Animação')
                    ->columns(2)
                    ->columnSpanFull()
                    ->description('Uma animação de canal com a mesma chave de uma global substitui a global para aquele canal.')
                    ->schema([
                        TextInput::make('name')
                            ->label('Nome')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('key')
                            ->label('Chave')
                            ->helperText('Usada em visual.params.animation do template lottie: letras minúsculas, números e _ (até 64).')
                            ->required()
                            ->maxLength(64)
                            ->regex('/^[a-z0-9_]+$/')
                            ->validationMessages([
                                'regex' => 'Use só letras minúsculas, números e _.',
                            ])
                            ->rule(fn (Get $get, ?Animation $record): UniqueIncludingTrashed => self::uniqueKeyRule($get('channel_id'), $record)),
                        Select::make('channel_id')
                            ->label('Canal')
                            ->placeholder('Global')
                            ->helperText('Vazio = animação global, disponível para todos os canais.')
                            ->options(fn (?Animation $record): array => self::channelOptions($record))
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
                        FileUpload::make('file')
                            ->label('Arquivo (Lottie JSON ou dotLottie)')
                            ->helperText(sprintf(
                                'Lottie JSON (.json) ou dotLottie (.lottie, v1 ou v2, com uma só animação), de até %d MB. Sem expressões, sem fontes remotas e sem imagens externas (só embutidas, ou dentro do próprio dotLottie). Duração, quadros por segundo e tamanho são lidos do arquivo.',
                                intdiv(AnimationFile::MAX_BYTES, 1_048_576),
                            ))
                            ->storeFiles(false)
                            ->maxSize(intdiv(AnimationFile::MAX_BYTES, 1024))
                            ->required(fn (string $operation): bool => $operation === 'create')
                            ->columnSpanFull(),
                        Toggle::make('loopable')
                            ->label('Repete (loop)')
                            ->helperText('Marcada: a animação repete até o fim da cena. Desmarcada: toca uma vez, esticada ou cortada para caber (0,8× a 1,25×).'),
                        TextInput::make('license')
                            ->label('Licença')
                            ->helperText('Ex.: Lottie Simple License.')
                            ->maxLength(255),
                        TextInput::make('source_url')
                            ->label('Link da origem')
                            ->url()
                            ->maxLength(2048),
                        TagsInput::make('tags')
                            ->label('Etiquetas')
                            ->placeholder('Nova etiqueta'),
                    ]),
            ]);
    }

    /**
     * The uploaded temporary file out of the form state (a single file, or a list keyed by upload id), if any.
     */
    public static function uploadedFile(mixed $state): ?TemporaryUploadedFile
    {
        $file = Arr::first(Arr::wrap($state), static fn (mixed $item): bool => $item instanceof TemporaryUploadedFile);

        return $file instanceof TemporaryUploadedFile ? $file : null;
    }

    /**
     * Active channels, plus the edited animation's own channel when it is soft-deleted (decision 44).
     *
     * @return array<string, string>
     */
    public static function channelOptions(?Animation $record): array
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
    private static function uniqueKeyRule(mixed $channelId, ?Animation $record): UniqueIncludingTrashed
    {
        $scope = Animation::withTrashed();

        if (filled($channelId)) {
            $scope->where('channel_id', $channelId);

            return new UniqueIncludingTrashed(
                scope: $scope,
                column: 'key',
                ignore: $record,
                message: 'Este canal já tem uma animação com esta chave.',
                trashedMessage: 'Este canal já tem uma animação excluída com esta chave — restaure-a na lista de excluídas.',
            );
        }

        $scope->whereNull('channel_id');

        return new UniqueIncludingTrashed(
            scope: $scope,
            column: 'key',
            ignore: $record,
            message: 'Já existe uma animação global com esta chave.',
            trashedMessage: 'Já existe uma animação global excluída com esta chave — restaure-a na lista de excluídas.',
        );
    }
}
