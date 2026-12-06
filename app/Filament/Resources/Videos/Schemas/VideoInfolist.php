<?php

declare(strict_types=1);

namespace App\Filament\Resources\Videos\Schemas;

use App\Domain\Audio\AudioScript;
use App\Domain\Audio\ElevenLabs\ElevenLabsAccount;
use App\Domain\Audio\NarrationAssembler;
use App\Domain\Costs\BudgetCheck;
use App\Domain\Costs\QuotaGate;
use App\Domain\Costs\UsdFormat;
use App\Domain\Costs\VideoBudget;
use App\Domain\Render\RenderAssets;
use App\Domain\Render\RenderProduction;
use App\Domain\Render\RenderSteps;
use App\Domain\Seo\SeoWarning;
use App\Domain\Seo\VideoSeo;
use App\Enums\PipelineStepName;
use App\Enums\Renderer;
use App\Enums\VideoKind;
use App\Enums\VideoStatus;
use App\Filament\Resources\Scripts\ScriptResource;
use App\Filament\Resources\Videos\RelationManagers\StepsRelationManager;
use App\Filament\Resources\Videos\Support\RenderFigures;
use App\Filament\Resources\Videos\Support\VideoFigures;
use App\Filament\Resources\Videos\Tables\VideosTable;
use App\Filament\Support\TrashedLabel;
use App\Http\Controllers\AssetMediaController;
use App\Models\Asset;
use App\Models\Video;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

/**
 * Header of the video page: the video, its budget (decision 59), the ElevenLabs credits (decision 60), the SEO
 * (decisions 69, 81), the thumbnail options (decision 99, {@see ThumbnailSection}), the full narration player, the
 * render and, when there is one, the side-by-side comparison of the two renderers (decision 102). The
 * steps (audio, images, music, captions, SEO, thumbnail) are in {@see StepsRelationManager}.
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
                        TextEntry::make('test_badge')
                            ->label('Modo teste')
                            ->badge()
                            ->color('warning')
                            ->state(fn (Video $record): ?string => VideosTable::testBadge($record))
                            ->helperText(fn (Video $record): ?string => VideosTable::testBadge($record) === null ? null : VideosTable::TEST_TOOLTIP)
                            ->visible(fn (Video $record): bool => $record->test_mode),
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
                Section::make('SEO')
                    ->description('Título, descrição (com os capítulos do áudio) e tags enviados ao YouTube (decisões 69 e 81). Use «Editar SEO» no topo da página.')
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('seo_summary')
                            ->hiddenLabel()
                            ->state(fn (Video $record): HtmlString|string => self::seo($record)),
                    ]),
                ThumbnailSection::make(),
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
                Section::make('Render')
                    ->description('Cenas renderizadas com o renderizador do vídeo (HyperFrames ou Remotion) e o vídeo final montado (narração, trilha, −14 LUFS; decisões 68, 75 e 92). Use «Renderizar» no topo da página. O render não tem custo.')
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('render_final')
                            ->label('Vídeo final')
                            ->state(fn (Video $record): HtmlString|string => RenderFigures::final(
                                app(RenderAssets::class)->final($record),
                                app(RenderProduction::class)->finalIsStale($record),
                            )),
                        TextEntry::make('render_assembly')
                            ->label('Montagem')
                            ->state(fn (Video $record): HtmlString|string => RenderFigures::assembly(RenderSteps::assemblyStep($record))),
                        TextEntry::make('render_compare_assembly')
                            ->label('Montagem da comparação')
                            ->visible(fn (Video $record): bool => RenderSteps::assemblyStep($record, PipelineStepName::RenderCompare) !== null)
                            ->state(fn (Video $record): HtmlString|string => RenderFigures::assembly(RenderSteps::assemblyStep($record, PipelineStepName::RenderCompare))),
                        Section::make('Cenas do render')
                            ->collapsible()
                            ->collapsed()
                            ->schema([
                                TextEntry::make('render_scenes')
                                    ->hiddenLabel()
                                    ->state(fn (Video $record): HtmlString|string => RenderFigures::scenes(
                                        $record,
                                        RenderSteps::sceneSteps($record),
                                        AudioScript::forVideo($record)->scenes->ids(),
                                    )),
                            ]),
                    ]),
                Section::make('Comparação de renderizadores')
                    ->description('O mesmo vídeo renderizado com o outro motor, com a mesma narração, trilha e montagem (decisão 102). O vídeo oficial, o status e o upload não mudam; «Tornar oficial» no topo da página troca os dois.')
                    ->columnSpanFull()
                    ->visible(fn (Video $record): bool => self::comparisonPair($record) !== null)
                    ->schema([
                        TextEntry::make('render_comparison')
                            ->hiddenLabel()
                            ->state(function (Video $record): HtmlString|string {
                                $pair = self::comparisonPair($record);

                                return $pair === null ? '' : RenderFigures::comparison(
                                    $pair[0],
                                    $pair[1],
                                    app(RenderProduction::class)->finalIsStale($record, $pair[1]),
                                );
                            }),
                    ]),
            ]);
    }

    /**
     * The official final and the comparison final, when both exist and can be played.
     *
     * @return array{0: Asset, 1: Asset}|null
     */
    public static function comparisonPair(Video $video): ?array
    {
        $assets = app(RenderAssets::class);
        $official = $assets->final($video);
        $comparison = $assets->comparison($video);

        if ($official === null || $comparison === null || ! AssetMediaController::serves($official) || ! AssetMediaController::serves($comparison)) {
            return null;
        }

        return [$official, $comparison];
    }

    public static function budget(Video $video): BudgetCheck
    {
        return app(VideoBudget::class)->check($video, '0');
    }

    /**
     * `videos.seo` as shown on the page: warnings ({@see SeoWarning::message()}), title, description and tags with
     * the YouTube counters. Every value is escaped.
     */
    public static function seo(Video $video): HtmlString|string
    {
        $seo = $video->getAttribute('seo');

        if (! is_array($seo)) {
            return 'Ainda não gerado: aparece quando todas as cenas tiverem áudio.';
        }

        $title = is_string($seo['title'] ?? null) ? $seo['title'] : '';
        $description = is_string($seo['description'] ?? null) ? $seo['description'] : '';
        $tags = is_array($seo['tags'] ?? null) ? array_values(array_filter($seo['tags'], is_string(...))) : [];
        $warnings = is_array($seo[VideoSeo::WARNINGS] ?? null) ? array_values(array_filter($seo[VideoSeo::WARNINGS], is_string(...))) : [];

        $html = '';
        foreach ($warnings as $code) {
            $html .= sprintf('<p style="color: rgb(180 83 9); margin-bottom: 0.25rem">⚠ %s</p>', e(SeoWarning::message($code)));
        }

        $html .= sprintf(
            '<p style="font-weight: 600; margin-top: 0.5rem">Título <small style="font-weight: 400">(%s)</small></p><p>%s</p>',
            e(VideoFigures::titleCounter($title)),
            e($title),
        );
        $html .= sprintf(
            '<p style="font-weight: 600; margin-top: 0.75rem">Descrição <small style="font-weight: 400">(%s)</small></p>'
            .'<div style="white-space: pre-wrap">%s</div>',
            e(VideoFigures::descriptionCounter($description)),
            e($description),
        );
        $html .= sprintf(
            '<p style="font-weight: 600; margin-top: 0.75rem">Tags <small style="font-weight: 400">(%s)</small></p><p>%s</p>',
            e(VideoFigures::tagsCounter($tags)),
            $tags === [] ? '—' : e(implode(', ', $tags)),
        );

        if (VideoSeo::isEdited($seo)) {
            $html .= '<p style="margin-top: 0.5rem; font-size: 0.875rem; color: rgb(107 114 128)">Editado no painel: um áudio novo só atualiza o bloco de capítulos.</p>';
        }

        return new HtmlString($html);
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
