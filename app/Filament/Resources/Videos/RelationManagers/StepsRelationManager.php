<?php

declare(strict_types=1);

namespace App\Filament\Resources\Videos\RelationManagers;

use App\Domain\Audio\AudioProduction;
use App\Domain\Audio\AudioScript;
use App\Domain\Audio\AudioStepAlreadyQueued;
use App\Domain\Costs\UsdFormat;
use App\Domain\Music\MusicProduction;
use App\Domain\Render\RenderActivity;
use App\Domain\Render\RenderInProgress;
use App\Domain\Thumbnails\ThumbnailAssets;
use App\Domain\Thumbnails\ThumbnailBusy;
use App\Domain\Thumbnails\ThumbnailProduction;
use App\Domain\Visuals\CharacterVisuals;
use App\Domain\Visuals\SceneImageAssets;
use App\Domain\Visuals\SceneImageMarkers;
use App\Domain\Visuals\VisualProduction;
use App\Domain\Visuals\VisualScript;
use App\Domain\Visuals\VisualScriptException;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Filament\Resources\Videos\Support\VideoFigures;
use App\Http\Controllers\AssetMediaController;
use App\Models\Asset;
use App\Models\CharacterClip;
use App\Models\PipelineStep;
use App\Models\ScriptRevision;
use App\Models\Video;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use Throwable;

/**
 * Every pipeline step of the video: `audio` per scene (script order), then `visual` per image scene, `music`,
 * `captions`, `seo` and the others, with status, attempts, estimate × real cost, error and the media (audio player,
 * image preview, track player). Per step: «Refazer áudio» / «Tentar de novo» (audio), «Refazer imagem» /
 * «Tentar de novo» (images), «Refazer trilha» / «Tentar de novo» (music). Steps are never created or deleted here.
 */
final class StepsRelationManager extends RelationManager
{
    protected static string $relationship = 'steps';

    protected static ?string $title = 'Etapas';

    protected static bool $isLazy = false;

    /** Whether the video's render is under way, read once per request. */
    private ?bool $renderInProgress = null;

    private ?VisualScript $script = null;

    private bool $scriptRead = false;

    /** @var array<string, string>|null */
    private ?array $clipOptions = null;

    /** Order of the step types in the table. */
    private const array ORDER = [
        PipelineStepName::Audio,
        PipelineStepName::Visual,
        PipelineStepName::Music,
        PipelineStepName::Captions,
        PipelineStepName::Seo,
        PipelineStepName::Thumbnail,
        PipelineStepName::Render,
        PipelineStepName::RenderCompare,
    ];

    /** Asset type shown for each step type (the thumbnail step shows its art). */
    private const array MEDIA = [
        'audio' => AssetType::Audio,
        'visual' => AssetType::Visual,
        'music' => AssetType::Music,
        'thumbnail' => AssetType::Thumbnail,
    ];

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $this->ordered($query
                ->with(['assets' => fn ($assets) => $assets->whereIn('type', array_values(self::MEDIA))])
                ->withSum('costLedger as real_cost_usd', 'cost_usd')))
            ->modelLabel('etapa')
            ->pluralModelLabel('etapas')
            ->paginated(false)
            ->columns([
                TextColumn::make('scene_key')
                    ->label('Cena')
                    ->fontFamily('mono')
                    ->placeholder('—'),
                TextColumn::make('step')
                    ->label('Etapa')
                    ->formatStateUsing(fn (PipelineStepName $state): string => $state->label()),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (PipelineStepStatus $state): string => $state->label())
                    ->color(fn (PipelineStepStatus $state): string => match ($state) {
                        PipelineStepStatus::Done => 'success',
                        PipelineStepStatus::Running => 'info',
                        PipelineStepStatus::Paused => 'warning',
                        PipelineStepStatus::Failed => 'danger',
                        PipelineStepStatus::Pending => 'gray',
                    }),
                TextColumn::make('attempts')
                    ->label('Tentativas'),
                TextColumn::make('estimated_cost_usd')
                    ->label('Estimado × real')
                    ->state(fn (PipelineStep $record): string => ($record->estimated_cost_usd === null
                        ? '—'
                        : UsdFormat::usd((string) $record->estimated_cost_usd, 4))
                        .' / '.VideoFigures::usd($record->getAttribute('real_cost_usd'))),
                TextColumn::make('duration')
                    ->label('Duração')
                    ->state(fn (PipelineStep $record): ?string => self::durationOf(self::mediaOf($record)))
                    ->placeholder('—'),
                TextColumn::make('reused')
                    ->label('Reaproveitado')
                    ->state(fn (PipelineStep $record): ?string => self::reusedLabel(self::mediaOf($record)))
                    ->placeholder('—'),
                TextColumn::make('error')
                    ->label('Erro / motivo')
                    ->state(fn (PipelineStep $record): ?string => $record->error
                        ?? ($record->step === PipelineStepName::Visual ? CharacterVisuals::manualClipWarning(self::mediaOf($record)) : null))
                    ->wrap()
                    ->color(fn (PipelineStep $record): string => $record->status === PipelineStepStatus::Failed ? 'danger' : 'warning')
                    ->placeholder('—'),
                TextColumn::make('player')
                    ->label('Mídia')
                    ->state(function (PipelineStep $record): ?HtmlString {
                        $media = self::mediaOf($record);
                        $html = in_array($record->step, [PipelineStepName::Visual, PipelineStepName::Thumbnail], true) ? VideoFigures::image($media) : VideoFigures::player($media);

                        return $html === null ? null : new HtmlString($html);
                    })
                    ->placeholder('—'),
            ])
            ->recordActions([
                ...array_map(
                    fn (Action $action): Action => $this->whileRendering($action),
                    [...$this->audioActions(), ...$this->imageActions(), ...$this->characterActions(), ...$this->musicActions()],
                ),
                $this->thumbnailRetryAction(),
            ]);
    }

    /**
     * Character scenes (decision 104): «Trocar clipe» (any clip of the character's bank, kept as a manual choice) and
     * «Usar imagem» (the image drawn from the character's references instead of the clip). «Refazer imagem» (above)
     * applies to a character scene that shows an image.
     *
     * @return list<Action>
     */
    private function characterActions(): array
    {
        return [
            Action::make('swapClip')
                ->label('Trocar clipe')
                ->icon(Heroicon::OutlinedFilm)
                ->color('gray')
                ->visible(fn (PipelineStep $record): bool => $this->isCharacterStep($record)
                    && in_array($record->status, [PipelineStepStatus::Done, PipelineStepStatus::Failed], true)
                    && $this->clipOptions() !== [])
                ->modalHeading(fn (PipelineStep $record): string => "Trocar o clipe da cena {$record->scene_key}")
                ->modalDescription('Qualquer clipe do banco do personagem, mesmo sem os códigos da cena. A escolha fica guardada: rodar a etapa de novo não a troca. Sem custo.')
                ->schema([
                    Select::make('clip_id')
                        ->label('Clipe')
                        ->options(fn (): array => $this->clipOptions())
                        ->required(),
                ])
                ->modalSubmitActionLabel('Usar este clipe')
                ->action(function (PipelineStep $record, array $data): void {
                    $clip = CharacterClip::query()->find($data['clip_id'] ?? null);

                    self::run(
                        function () use ($record, $clip): bool {
                            if ($clip === null) {
                                throw new InvalidArgumentException('Clip not found.');
                            }

                            app(CharacterVisuals::class)->chooseClip($record, $clip);

                            return true;
                        },
                        "Clipe da cena {$record->scene_key} trocado",
                        'Clipe não trocado',
                    );
                }),
            Action::make('useImage')
                ->label('Usar imagem')
                ->icon(Heroicon::OutlinedPhoto)
                ->color('gray')
                ->visible(fn (PipelineStep $record): bool => $this->isCharacterStep($record)
                    && $record->status === PipelineStepStatus::Done
                    && AssetMediaController::isClip(self::mediaOf($record)))
                ->requiresConfirmation()
                ->modalHeading(fn (PipelineStep $record): string => "Usar imagem na cena {$record->scene_key}")
                ->modalDescription(fn (PipelineStep $record): string => 'Gera no Gemini uma imagem do personagem a partir da folha e do cenário aprovados (reaproveitada quando já existe) e a usa no lugar do clipe. '
                    .self::estimateSentence(app(VisualProduction::class)->redoEstimate($record)))
                ->modalSubmitActionLabel('Usar imagem')
                ->action(function (PipelineStep $record): void {
                    self::run(
                        fn (): bool => ! SceneImageMarkers::isQueued((string) $record->getKey()) && app(VisualProduction::class)->useImage($record),
                        "Imagem da cena {$record->scene_key} na fila",
                        'Imagem não pedida',
                        "A cena {$record->scene_key} já está na fila: nada foi alterado.",
                    );
                }),
            Action::make('automaticChoice')
                ->label('Voltar à escolha automática')
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('gray')
                ->visible(fn (PipelineStep $record): bool => $this->isCharacterStep($record)
                    && in_array($record->status, [PipelineStepStatus::Done, PipelineStepStatus::Failed], true)
                    && self::isManual(self::mediaOf($record)))
                ->requiresConfirmation()
                ->modalHeading(fn (PipelineStep $record): string => "Voltar à escolha automática da cena {$record->scene_key}")
                ->modalDescription(fn (PipelineStep $record): string => 'Descarta a escolha manual: a cena usa de novo o clipe do banco que combina com ela ou, sem clipe, a imagem a partir das referências. '
                    .self::estimateSentence(app(VisualProduction::class)->automaticEstimate($record)))
                ->modalSubmitActionLabel('Voltar ao automático')
                ->action(function (PipelineStep $record): void {
                    self::run(
                        fn (): bool => app(VisualProduction::class)->returnToAutomatic($record),
                        "Cena {$record->scene_key} na escolha automática",
                        'Escolha não alterada',
                        "A cena {$record->scene_key} já está na fila: nada foi alterado.",
                    );
                }),
        ];
    }

    private function isCharacterStep(PipelineStep $step): bool
    {
        return $step->step === PipelineStepName::Visual && $step->scene_key !== null
            && in_array($step->scene_key, $this->script()?->characterSceneIds() ?? [], true);
    }

    /**
     * The owner video's scenes as the image steps see them, read once per request; null when they cannot be read.
     */
    private function script(): ?VisualScript
    {
        if ($this->scriptRead) {
            return $this->script;
        }

        $this->scriptRead = true;
        /** @var Video $video */
        $video = $this->getOwnerRecord();

        try {
            $this->script = VisualScript::for($video);
        } catch (VisualScriptException) {
            $this->script = null;
        }

        return $this->script;
    }

    /**
     * Clips of the channel character's bank, for «Trocar clipe»: id → «label · codes · duration».
     *
     * @return array<string, string>
     */
    private function clipOptions(): array
    {
        if ($this->clipOptions !== null) {
            return $this->clipOptions;
        }

        $character = $this->script()?->character;
        $options = [];

        foreach ($character === null ? [] : $character->clips()->orderBy('label')->orderBy('id')->get() as $clip) {
            $codes = $clip->normalisedCodes();
            $options[(string) $clip->getKey()] = sprintf(
                '%s · %s · %s s%s',
                $clip->label ?? 'sem rótulo',
                $codes === [] ? 'sem códigos' : implode(', ', $codes),
                number_format($clip->duration_ms / 1000, 1, ',', '.'),
                $clip->reusable ? '' : ' (não reutilizável)',
            );
        }

        return $this->clipOptions = $options;
    }

    /**
     * «Tentar de novo» on a failed `thumbnail` step (decision 99): the video's art is reused when it is still there (a
     * failed composition composes again without a new call); the render does not block it.
     */
    private function thumbnailRetryAction(): Action
    {
        return Action::make('retryThumbnail')
            ->label('Tentar de novo')
            ->icon(Heroicon::OutlinedPlay)
            ->color('warning')
            ->visible(fn (PipelineStep $record): bool => $record->step === PipelineStepName::Thumbnail && $record->status === PipelineStepStatus::Failed)
            ->requiresConfirmation()
            ->modalHeading('Tentar de novo a thumbnail')
            ->modalDescription(fn (PipelineStep $record): string => 'Reaproveita a arte quando ela existe (sem custo) e recompõe as 3 opções. Se a arte precisar ser gerada: '
                .self::estimateSentence(app(ThumbnailProduction::class)->redoEstimate($record)))
            ->modalSubmitActionLabel('Tentar de novo')
            ->action(function (PipelineStep $record): void {
                self::run(
                    fn (): bool => self::queued(fn () => app(ThumbnailProduction::class)->retry($record)),
                    'Thumbnail na fila',
                    'Thumbnail não enfileirada',
                );
            });
    }

    /**
     * While the video's render is under way, redoing or retrying an input of it is disabled (T14f H1; the services
     * refuse it too).
     */
    private function whileRendering(Action $action): Action
    {
        return $action
            ->disabled(fn (): bool => $this->renderInProgress())
            ->tooltip(fn (): ?string => $this->renderInProgress() ? RenderInProgress::MESSAGE : null);
    }

    private function renderInProgress(): bool
    {
        if ($this->renderInProgress === null) {
            /** @var Video $video */
            $video = $this->getOwnerRecord();
            $this->renderInProgress = app(RenderActivity::class)->isInProgress($video);
        }

        return $this->renderInProgress;
    }

    /**
     * @return list<Action>
     */
    private function audioActions(): array
    {
        return [
            Action::make('redoAudio')
                ->label('Refazer áudio')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->visible(fn (PipelineStep $record): bool => self::isScene($record, PipelineStepName::Audio, PipelineStepStatus::Done))
                ->requiresConfirmation()
                ->modalHeading(fn (PipelineStep $record): string => "Refazer o áudio da cena {$record->scene_key}")
                ->modalDescription(function (PipelineStep $record): string {
                    $estimate = app(AudioProduction::class)->redoEstimate($record);

                    return 'Gera o áudio desta cena de novo na ElevenLabs, sem reaproveitar, e monta a narração completa outra vez. '
                        .self::estimateSentence($estimate);
                })
                ->modalSubmitActionLabel('Refazer')
                ->action(function (PipelineStep $record): void {
                    self::run(fn (): bool => self::queued(fn () => app(AudioProduction::class)->redo($record)), "Áudio da cena {$record->scene_key} na fila", 'Áudio não refeito');
                }),
            Action::make('retryStep')
                ->label('Tentar de novo')
                ->icon(Heroicon::OutlinedPlay)
                ->color('warning')
                ->visible(fn (PipelineStep $record): bool => self::isScene($record, PipelineStepName::Audio, PipelineStepStatus::Failed))
                ->requiresConfirmation()
                ->modalHeading(fn (PipelineStep $record): string => "Tentar de novo a cena {$record->scene_key}")
                ->modalSubmitActionLabel('Tentar de novo')
                ->action(function (PipelineStep $record): void {
                    self::run(fn (): bool => self::queued(fn () => app(AudioProduction::class)->retry($record)), "Cena {$record->scene_key} na fila", 'Cena não enfileirada');
                }),
        ];
    }

    /**
     * @return list<Action>
     */
    private function imageActions(): array
    {
        return [
            Action::make('redoImage')
                ->label('Refazer imagem')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->visible(fn (PipelineStep $record): bool => self::isScene($record, PipelineStepName::Visual, PipelineStepStatus::Done)
                    && ! AssetMediaController::isClip(self::mediaOf($record)))
                ->requiresConfirmation()
                ->modalHeading(fn (PipelineStep $record): string => "Refazer a imagem da cena {$record->scene_key}")
                ->modalDescription(fn (PipelineStep $record): string => 'Gera a imagem desta cena de novo no Gemini, sem reaproveitar. '
                    .self::estimateSentence(app(VisualProduction::class)->redoEstimate($record)))
                ->modalSubmitActionLabel('Refazer')
                ->action(function (PipelineStep $record): void {
                    self::run(
                        // Checked first (T14d L1): redo() would mark the redo and reset the step before finding out.
                        fn (): bool => ! SceneImageMarkers::isQueued((string) $record->getKey()) && app(VisualProduction::class)->redo($record),
                        "Imagem da cena {$record->scene_key} na fila",
                        'Imagem não refeita',
                        "A imagem da cena {$record->scene_key} já está na fila: nada foi alterado. Tente de novo quando o job terminar.",
                    );
                }),
            Action::make('retryImage')
                ->label('Tentar de novo')
                ->icon(Heroicon::OutlinedPlay)
                ->color('warning')
                ->visible(fn (PipelineStep $record): bool => self::isScene($record, PipelineStepName::Visual, PipelineStepStatus::Failed))
                ->requiresConfirmation()
                ->modalHeading(fn (PipelineStep $record): string => "Tentar de novo a imagem da cena {$record->scene_key}")
                ->modalDescription(fn (PipelineStep $record): string => self::estimateSentence(app(VisualProduction::class)->redoEstimate($record)))
                ->modalSubmitActionLabel('Tentar de novo')
                ->action(function (PipelineStep $record): void {
                    self::run(
                        fn (): bool => ! SceneImageMarkers::isQueued((string) $record->getKey()) && app(VisualProduction::class)->retry($record),
                        "Imagem da cena {$record->scene_key} na fila",
                        'Imagem não enfileirada',
                        "A imagem da cena {$record->scene_key} já está na fila: nada foi alterado.",
                    );
                }),
        ];
    }

    /**
     * @return list<Action>
     */
    private function musicActions(): array
    {
        return [
            Action::make('redoMusic')
                ->label('Refazer trilha')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->visible(fn (PipelineStep $record): bool => $record->step === PipelineStepName::Music && $record->status === PipelineStepStatus::Done)
                ->requiresConfirmation()
                ->modalHeading('Refazer a trilha musical')
                ->modalDescription(fn (PipelineStep $record): string => 'Gera a trilha de novo na ElevenLabs Music, sem reaproveitar. '
                    .self::estimateSentence(app(MusicProduction::class)->redoEstimate($record)))
                ->modalSubmitActionLabel('Refazer')
                ->action(function (PipelineStep $record): void {
                    self::run(
                        fn (): bool => app(MusicProduction::class)->redo($record),
                        'Trilha na fila',
                        'Trilha não refeita',
                        'A trilha já está na fila.',
                    );
                }),
            Action::make('retryMusic')
                ->label('Tentar de novo')
                ->icon(Heroicon::OutlinedPlay)
                ->color('warning')
                ->visible(fn (PipelineStep $record): bool => $record->step === PipelineStepName::Music && $record->status === PipelineStepStatus::Failed)
                ->requiresConfirmation()
                ->modalHeading('Tentar de novo a trilha musical')
                ->modalSubmitActionLabel('Tentar de novo')
                ->action(function (PipelineStep $record): void {
                    self::run(
                        fn (): bool => app(MusicProduction::class)->retry($record),
                        'Trilha na fila',
                        'Trilha não enfileirada',
                        'A trilha já está na fila.',
                    );
                }),
        ];
    }

    /**
     * Runs a redo/retry and always answers with a notification, never a 500 (T09b L7): the step changed meanwhile
     * (e.g. a double click) or a job for it is already queued (the action returned false, or the audio said so).
     *
     * @param  Closure(): bool  $action  true when a job was queued now
     */
    private static function run(Closure $action, string $success, string $refused, string $alreadyQueued = ''): void
    {
        try {
            $queued = $action();
        } catch (RenderInProgress|ThumbnailBusy $exception) {
            Notification::make()->warning()->title($refused)->body(e($exception->getMessage()))->send();

            return;
        } catch (AudioStepAlreadyQueued $exception) {
            Notification::make()->warning()->title($refused)->body(e($exception->getMessage()))->send();

            return;
        } catch (InvalidArgumentException) {
            Notification::make()->warning()->title($refused)->body('A etapa mudou de status enquanto a página estava aberta: atualize a página.')->send();

            return;
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->danger()->title($refused)->body('Erro inesperado (registrado no log); a fila pode estar indisponível. Tente de novo em instantes.')->send();

            return;
        }

        if (! $queued) {
            Notification::make()->warning()->title('Já está na fila')->body(e($alreadyQueued))->send();

            return;
        }

        Notification::make()->success()->title(e($success))->send();
    }

    /**
     * Adapts the audio actions (which throw {@see AudioStepAlreadyQueued} instead of returning false).
     *
     * @param  Closure(): void  $action
     */
    private static function queued(Closure $action): bool
    {
        $action();

        return true;
    }

    private static function estimateSentence(?string $estimate): string
    {
        return $estimate === null ? 'Custo estimado: sem preço vigente.' : 'Custo estimado: '.UsdFormat::usd($estimate, 4).'.';
    }

    private static function isManual(?Asset $asset): bool
    {
        return $asset !== null && (SceneImageAssets::meta($asset)['manual'] ?? false) === true;
    }

    private static function isScene(PipelineStep $step, PipelineStepName $name, PipelineStepStatus $status): bool
    {
        return $step->step === $name && $step->scene_key !== null && $step->status === $status;
    }

    /**
     * Audio steps first, in the script's scene order; then images (scene order), music, captions, SEO, the others.
     *
     * @param  Builder<PipelineStep>  $query
     * @return Builder<PipelineStep>
     */
    private function ordered(Builder $query): Builder
    {
        /** @var Video $video */
        $video = $this->getOwnerRecord();
        $revision = ScriptRevision::query()->find($video->script_revision_id);
        $ids = $revision === null ? [] : AudioScript::for($revision)->scenes->ids();

        $cases = implode(' ', array_map(static fn (int $index): string => "WHEN ? THEN {$index}", array_keys(self::ORDER)));
        $query->orderByRaw(
            "CASE step {$cases} ELSE ".count(self::ORDER).' END',
            array_map(static fn (PipelineStepName $name): string => $name->value, self::ORDER),
        );

        if ($ids !== []) {
            $query->orderByRaw('FIELD(scene_key, '.implode(', ', array_fill(0, count($ids), '?')).')', $ids);
        }

        return $query->orderBy('created_at');
    }

    /**
     * The step's media asset (audio, image, track or the thumbnail art), when it has one.
     */
    private static function mediaOf(PipelineStep $step): ?Asset
    {
        $type = self::MEDIA[$step->step->value] ?? null;

        if ($type === AssetType::Thumbnail) {
            return $step->assets->first(fn (Asset $asset): bool => $asset->type === $type
                && (SceneImageAssets::meta($asset)['kind'] ?? null) === ThumbnailAssets::KIND_ART);
        }

        return $type === null ? null : $step->assets->firstWhere('type', $type);
    }

    private static function durationOf(?Asset $media): ?string
    {
        $meta = $media === null ? [] : $media->getAttribute('meta');
        $ms = is_array($meta) ? ($meta['duration_ms'] ?? $meta['length_ms'] ?? null) : null;

        return is_int($ms) ? number_format($ms / 1000, 1, ',', '.').' s' : null;
    }

    private static function reusedLabel(?Asset $media): ?string
    {
        if ($media === null) {
            return null;
        }

        $meta = $media->getAttribute('meta');

        return (is_array($meta) ? ($meta['reused_from_asset_id'] ?? null) : null) === null ? 'não' : 'sim';
    }
}
