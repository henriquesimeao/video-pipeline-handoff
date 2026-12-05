<?php

declare(strict_types=1);

namespace App\Filament\Resources\Videos\RelationManagers;

use App\Domain\Audio\AudioProduction;
use App\Domain\Audio\AudioScript;
use App\Domain\Audio\AudioStepAlreadyQueued;
use App\Domain\Audio\SceneAudioAssets;
use App\Domain\Costs\UsdFormat;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Filament\Resources\Videos\Support\VideoFigures;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\ScriptRevision;
use App\Models\Video;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;

/**
 * The video's pipeline steps: one `audio` step per scene, in script order, then the others (captions).
 * «Refazer áudio» on a finished scene and «Tentar de novo» on a failed one. Steps are never created or deleted here.
 */
final class StepsRelationManager extends RelationManager
{
    protected static string $relationship = 'steps';

    protected static ?string $title = 'Etapas por cena';

    protected static bool $isLazy = false;

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $this->ordered($query
                ->with(['assets' => fn ($assets) => $assets->where('type', AssetType::Audio)])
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
                    ->state(fn (PipelineStep $record): ?string => self::durationOf(self::audioOf($record)))
                    ->placeholder('—'),
                TextColumn::make('reused')
                    ->label('Reaproveitado')
                    ->state(fn (PipelineStep $record): ?string => self::reusedLabel(self::audioOf($record)))
                    ->placeholder('—'),
                TextColumn::make('error')
                    ->label('Erro / motivo')
                    ->wrap()
                    ->color(fn (PipelineStep $record): string => $record->status === PipelineStepStatus::Failed ? 'danger' : 'warning')
                    ->placeholder('—'),
                TextColumn::make('player')
                    ->label('Áudio')
                    ->state(function (PipelineStep $record): ?HtmlString {
                        $player = VideoFigures::player(self::audioOf($record));

                        return $player === null ? null : new HtmlString($player);
                    })
                    ->placeholder('—'),
            ])
            ->recordActions([
                Action::make('redoAudio')
                    ->label('Refazer áudio')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('gray')
                    ->visible(fn (PipelineStep $record): bool => $record->step === PipelineStepName::Audio
                        && $record->scene_key !== null
                        && $record->status === PipelineStepStatus::Done)
                    ->requiresConfirmation()
                    ->modalHeading(fn (PipelineStep $record): string => "Refazer o áudio da cena {$record->scene_key}")
                    ->modalDescription(function (PipelineStep $record): string {
                        $estimate = app(AudioProduction::class)->redoEstimate($record);

                        return 'Gera o áudio desta cena de novo na ElevenLabs, sem reaproveitar, e monta a narração completa outra vez. '
                            .($estimate === null ? 'Custo estimado: sem preço vigente.' : 'Custo estimado: '.UsdFormat::usd($estimate, 4).'.');
                    })
                    ->modalSubmitActionLabel('Refazer')
                    ->action(function (PipelineStep $record): void {
                        self::run(fn () => app(AudioProduction::class)->redo($record), "Áudio da cena {$record->scene_key} na fila", 'Áudio não refeito');
                    }),
                Action::make('retryStep')
                    ->label('Tentar de novo')
                    ->icon(Heroicon::OutlinedPlay)
                    ->color('warning')
                    ->visible(fn (PipelineStep $record): bool => $record->step === PipelineStepName::Audio
                        && $record->scene_key !== null
                        && $record->status === PipelineStepStatus::Failed)
                    ->requiresConfirmation()
                    ->modalHeading(fn (PipelineStep $record): string => "Tentar de novo a cena {$record->scene_key}")
                    ->modalSubmitActionLabel('Tentar de novo')
                    ->action(function (PipelineStep $record): void {
                        self::run(fn () => app(AudioProduction::class)->retry($record), "Cena {$record->scene_key} na fila", 'Cena não enfileirada');
                    }),
            ]);
    }

    /**
     * Runs «Refazer áudio» / «Tentar de novo» and always answers with a notification, never a 500 (T09b L7): the
     * step changed meanwhile (e.g. a double click) or a job for it is already queued.
     *
     * @param  Closure(): void  $action
     */
    private static function run(Closure $action, string $success, string $refused): void
    {
        try {
            $action();
        } catch (AudioStepAlreadyQueued $queued) {
            Notification::make()->warning()->title($refused)->body(e($queued->getMessage()))->send();

            return;
        } catch (InvalidArgumentException) {
            Notification::make()->warning()->title($refused)->body('A etapa mudou de status enquanto a página estava aberta: atualize a página.')->send();

            return;
        }

        Notification::make()->success()->title(e($success))->send();
    }

    /**
     * Audio steps first, in the script's scene order; then the other steps.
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

        $query->orderByRaw('CASE WHEN step = ? THEN 0 ELSE 1 END', [PipelineStepName::Audio->value]);

        if ($ids !== []) {
            $query->orderByRaw('FIELD(scene_key, '.implode(', ', array_fill(0, count($ids), '?')).')', $ids);
        }

        return $query->orderBy('created_at');
    }

    private static function audioOf(PipelineStep $step): ?Asset
    {
        return $step->assets->firstWhere('type', AssetType::Audio);
    }

    private static function durationOf(?Asset $audio): ?string
    {
        $ms = $audio === null ? null : (SceneAudioAssets::meta($audio)['duration_ms'] ?? null);

        return is_int($ms) ? number_format($ms / 1000, 1, ',', '.').' s' : null;
    }

    private static function reusedLabel(?Asset $audio): ?string
    {
        if ($audio === null) {
            return null;
        }

        return (SceneAudioAssets::meta($audio)['reused_from_asset_id'] ?? null) === null ? 'não' : 'sim';
    }
}
