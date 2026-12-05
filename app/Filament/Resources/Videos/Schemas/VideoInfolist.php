<?php

declare(strict_types=1);

namespace App\Filament\Resources\Videos\Schemas;

use App\Domain\Audio\ElevenLabs\ElevenLabsAccount;
use App\Domain\Audio\NarrationAssembler;
use App\Domain\Costs\BudgetCheck;
use App\Domain\Costs\QuotaGate;
use App\Domain\Costs\UsdFormat;
use App\Domain\Costs\VideoBudget;
use App\Enums\Renderer;
use App\Enums\VideoKind;
use App\Enums\VideoStatus;
use App\Filament\Resources\Scripts\ScriptResource;
use App\Filament\Resources\Videos\RelationManagers\StepsRelationManager;
use App\Filament\Resources\Videos\Support\VideoFigures;
use App\Filament\Resources\Videos\Tables\VideosTable;
use App\Filament\Support\TrashedLabel;
use App\Models\Video;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

/**
 * Header of the video page: the video, its budget (decision 59), the ElevenLabs credits (decision 60) and the full
 * narration player. The per-scene steps are in {@see StepsRelationManager}.
 */
final class VideoInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Vídeo')
                    ->columnSpanFull()
                    ->columns(4)
                    ->schema([
                        TextEntry::make('script_title')
                            ->label('Roteiro')
                            ->state(fn (Video $record): ?string => VideoFigures::scriptTitle($record))
                            ->url(fn (Video $record): ?string => $record->scriptRevision === null ? null : ScriptResource::getUrl('view', [
                                'record' => $record->scriptRevision->script_id,
                                'revision' => $record->scriptRevision->revision,
                            ]))
                            ->columnSpan(2),
                        TextEntry::make('channel_name')
                            ->label('Canal')
                            ->state(fn (Video $record): ?string => TrashedLabel::for($record->resolveChannel(), 'name')),
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->formatStateUsing(fn (VideoStatus $state): string => $state->label())
                            ->color(fn (VideoStatus $state): string => VideosTable::statusColor($state)),
                        TextEntry::make('kind')
                            ->label('Tipo')
                            ->formatStateUsing(fn (VideoKind $state): string => $state->label()),
                        TextEntry::make('renderer')
                            ->label('Renderizador')
                            ->formatStateUsing(fn (Renderer $state): string => $state->label()),
                        TextEntry::make('duration_ms')
                            ->label('Duração')
                            ->formatStateUsing(fn (?int $state): ?string => VideoFigures::duration($state))
                            ->placeholder('—'),
                        TextEntry::make('created_at')
                            ->label('Criado em')
                            ->dateTime('d/m/Y H:i'),
                    ]),
                Section::make('Orçamento')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('budget_spent')
                            ->label('Gasto')
                            ->state(fn (Video $record): string => UsdFormat::usd(self::budget($record)->spentUsd, 4)),
                        TextEntry::make('budget_projected')
                            ->label('Previsto (gasto + etapas pendentes)')
                            ->state(fn (Video $record): string => UsdFormat::usd(self::budget($record)->projectedTotalUsd, 4)),
                        TextEntry::make('budget_limit')
                            ->label('Limite')
                            ->state(fn (Video $record): string => self::limit(self::budget($record))),
                    ]),
                Section::make('Créditos ElevenLabs')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('credits_used')
                            ->label('Usados no ciclo')
                            ->state(fn (): string => self::creditsUsed()),
                        TextEntry::make('credits_reset')
                            ->label('Renovação (São Paulo)')
                            ->state(fn (): string => self::creditsReset()),
                        TextEntry::make('credits_extra')
                            ->label('Extras aprovados no ciclo')
                            ->state(fn (): string => self::creditsExtra()),
                    ]),
                Section::make('Narração completa')
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('narration_player')
                            ->hiddenLabel()
                            ->state(function (Video $record): HtmlString|string {
                                $assembler = app(NarrationAssembler::class);
                                $player = VideoFigures::player($assembler->narration($record));
                                $problem = $assembler->problem($record);
                                $problemHtml = $problem === null
                                    ? ''
                                    : '<p style="color: rgb(185 28 28); margin-bottom: 0.5rem">'.e($problem).'</p>';

                                if ($player === null) {
                                    return $problem === null
                                        ? 'Ainda não gerada: aparece quando todas as cenas tiverem áudio.'
                                        : new HtmlString($problemHtml);
                                }

                                return new HtmlString($problemHtml.$player);
                            }),
                    ]),
            ]);
    }

    public static function budget(Video $video): BudgetCheck
    {
        return app(VideoBudget::class)->check($video, '0');
    }

    private static function limit(BudgetCheck $check): string
    {
        return UsdFormat::usd($check->limitUsd, 2).($check->limitSource === BudgetCheck::LIMIT_FROM_APPROVAL
            ? ' (teto aprovado)'
            : ' (orçamento do canal)');
    }

    private static function creditsUsed(): string
    {
        $subscription = app(ElevenLabsAccount::class)->trySubscription();

        return $subscription === null
            ? 'indisponível'
            : UsdFormat::credits($subscription->characterCount).' de '.UsdFormat::credits($subscription->characterLimit);
    }

    private static function creditsReset(): string
    {
        $subscription = app(ElevenLabsAccount::class)->trySubscription();

        if ($subscription === null) {
            return 'indisponível';
        }

        return $subscription->resetsAt?->setTimezone((string) config('app.display_timezone'))->format('d/m/Y H:i') ?? '—';
    }

    private static function creditsExtra(): string
    {
        $subscription = app(ElevenLabsAccount::class)->trySubscription();
        $quota = $subscription === null ? null : ElevenLabsAccount::quota($subscription);

        return $quota === null ? '—' : UsdFormat::credits(app(QuotaGate::class)->check($quota, 0)->approvedExtra);
    }
}
