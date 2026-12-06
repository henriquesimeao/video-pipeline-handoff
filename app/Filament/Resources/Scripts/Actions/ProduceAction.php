<?php

declare(strict_types=1);

namespace App\Filament\Resources\Scripts\Actions;

use App\Domain\Audio\ProductionBlocked;
use App\Domain\Costs\UsdFormat;
use App\Domain\Production\ProductionDispatchFailed;
use App\Domain\Production\ProductionSummary;
use App\Domain\Production\VideoProduction;
use App\Enums\VideoKind;
use App\Filament\Resources\Videos\Support\VideoFigures;
use App\Filament\Resources\Videos\VideoResource;
use App\Models\ScriptRevision;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Livewire\Component;
use Throwable;

/**
 * «Produzir» (decision 49, T14b): starts the long video (or the Short of a short script) of the selected revision —
 * its audio, captions, SEO, background track and scene images. Disabled, with the reasons as tooltip, while
 * {@see VideoProduction::blockers()} is not empty (voice, ElevenLabs, `GEMINI_API_KEY`, a Short missing from the
 * revision). The confirmation shows, per part, what will be sent and spent, and the total against the channel budget,
 * before anything is paid for. Every failure ends in a notification, never a 500 (T14d L6): when the queue refuses the
 * jobs after the video was created ({@see ProductionDispatchFailed}), the page goes to the video so «Retomar» can
 * queue them later.
 *
 * «Produzir em modo teste» ({@see testMode()}, decision 93): offered only when the ElevenLabs plan was read and
 * cannot produce `pcm_44100`. Same flow, with an explicit warning: narration at 24 kHz, a track only when the plan
 * allows music, costs recorded as usual, and the video is marked «Teste» and can never be uploaded.
 */
final class ProduceAction
{
    /**
     * @param  Closure(): ?ScriptRevision  $revision  the revision shown on the page
     */
    public static function make(Closure $revision): Action
    {
        return self::build($revision, testMode: false);
    }

    /**
     * «Produzir em modo teste».
     *
     * @param  Closure(): ?ScriptRevision  $revision  the revision shown on the page
     */
    public static function testMode(Closure $revision): Action
    {
        return self::build($revision, testMode: true);
    }

    /**
     * @param  Closure(): ?ScriptRevision  $revision
     */
    private static function build(Closure $revision, bool $testMode): Action
    {
        /** @var array<string, list<string>> $memo blockers per revision id, for the request */
        $memo = [];
        $blockers = static function () use ($revision, &$memo, $testMode): array {
            $selected = $revision();

            if ($selected === null) {
                return [];
            }

            return $memo[(string) $selected->getKey()] ??= app(VideoProduction::class)->blockers($selected, testMode: $testMode);
        };

        return Action::make($testMode ? 'produceTest' : 'produce')
            ->label(fn (): string => sprintf($testMode ? 'Produzir em modo teste (revisão %d)' : 'Produzir (revisão %d)', $revision()->revision ?? 0))
            ->icon($testMode ? Heroicon::OutlinedBeaker : Heroicon::OutlinedPlay)
            ->color($testMode ? 'warning' : 'primary')
            ->visible(fn (): bool => $revision() !== null && (! $testMode || app(VideoProduction::class)->testModeOffered()))
            ->disabled(fn (): bool => $blockers() !== [])
            ->tooltip(fn (): ?string => $blockers() === [] ? null : implode(' ', $blockers()))
            ->requiresConfirmation()
            ->modalIcon($testMode ? Heroicon::OutlinedBeaker : Heroicon::OutlinedPlay)
            ->modalHeading(fn (): string => sprintf($testMode ? 'Produzir a revisão %d em modo teste' : 'Produzir a revisão %d', $revision()->revision ?? 0))
            ->modalDescription($testMode
                ? 'MODO TESTE: o plano da ElevenLabs não gera 44,1 kHz, então a narração sai em 24 kHz (pcm_24000), abaixo da '
                    .'qualidade de produção. A trilha só é gerada se o plano permitir música. Os custos são registrados normalmente. '
                    .'O vídeo fica marcado «Teste» e nunca poderá ser enviado ao YouTube (sem upload).'
                : 'Gera o áudio de cada cena e a trilha na ElevenLabs e as imagens das cenas e a arte da thumbnail no Gemini (com custo); '
                    .'depois as legendas, o SEO e as 3 opções de thumbnail.')
            ->modalWidth('2xl')
            ->modalContent(function () use ($revision, $testMode): ?HtmlString {
                $selected = $revision();

                return $selected === null ? null : self::summary(app(VideoProduction::class)->plan($selected, testMode: $testMode));
            })
            ->modalSubmitActionLabel($testMode ? 'Produzir em modo teste' : 'Produzir')
            ->action(function (Component $livewire) use ($revision, &$memo, $testMode): void {
                $selected = $revision();
                if ($selected === null) {
                    return;
                }

                try {
                    $video = app(VideoProduction::class)->start($selected, $testMode);
                } catch (ProductionBlocked $blocked) {
                    Notification::make()->danger()->title('Não foi possível produzir')->body(e($blocked->getMessage()))->send();

                    return;
                } catch (ProductionDispatchFailed $failed) {
                    // The video exists (logged by the service): show it, so «Retomar» can queue its steps.
                    Notification::make()->danger()->title('Vídeo criado, mas a fila não aceitou os jobs')
                        ->body(e($failed->getMessage()))
                        ->persistent()
                        ->send();
                    $livewire->redirect(VideoResource::getUrl('view', ['record' => $failed->video]));

                    return;
                } catch (Throwable $exception) {
                    Log::error('«Produzir» falhou com um erro inesperado.', [
                        'script_revision_id' => $selected->getKey(),
                        'exception' => $exception,
                    ]);
                    Notification::make()->danger()->title('Não foi possível produzir')
                        ->body('Erro inesperado (registrado no log). Confira a lista de vídeos antes de tentar de novo.')
                        ->send();

                    return;
                } finally {
                    $memo = [];
                }

                Notification::make()->success()->title($testMode ? 'Produção em modo teste iniciada' : 'Produção iniciada')
                    ->body('O áudio das cenas, as imagens e a trilha estão na fila.')
                    ->send();
                $livewire->redirect(VideoResource::getUrl('view', ['record' => $video]));
            });
    }

    /**
     * The numbers of the confirmation, per part, every value escaped.
     */
    public static function summary(ProductionSummary $summary): HtmlString
    {
        $plan = $summary->audio;

        $html = self::section('Áudio', [
            'Cenas' => sprintf('%d (%d com áudio reaproveitado, sem custo)', count($plan->scenes), $plan->reusedScenes),
            'Caracteres a enviar (com audio tags)' => UsdFormat::credits($plan->characters),
            'Créditos a gastar' => UsdFormat::credits($plan->credits),
            'Custo estimado' => $plan->estimatedCostUsd !== null ? UsdFormat::usd($plan->estimatedCostUsd, 4) : (string) $plan->priceProblem,
        ]);

        $html .= self::section('Imagens', $summary->images === null
            ? ['Imagens' => (string) $summary->imagesProblem]
            : [
                'Imagens' => $summary->imageCount() === 0
                    ? 'nenhuma cena com imagem gerada'
                    : sprintf('%d (%d reaproveitada(s), sem custo)', $summary->imageCount(), $summary->reusedImages()),
                'Imagens das cenas' => (string) $summary->sceneImageCount(),
                ...($summary->characterSceneCount() === 0 ? [] : ['Cenas do personagem (decisão 104)' => sprintf(
                    '%d (%d com clipe do banco, sem custo (estimado; pode virar imagem%s); %d com imagem a partir das referências)',
                    $summary->characterSceneCount(),
                    $summary->characterClipCount(),
                    $summary->characterClipCount() === 0 ? '' : ' (~'.self::usdOr($summary->characterClipFallbackUsd(), 'sem preço vigente').')',
                    $summary->characterSceneCount() - $summary->characterClipCount(),
                )]),
                'Arte da thumbnail (3 layouts, decisão 99)' => self::thumbnail($summary),
                'Custo estimado das imagens' => self::usdOr($summary->imagesEstimateUsd(), 'sem preço vigente para as imagens: cadastre-o em Preços'),
            ]);

        $music = $summary->music;
        $html .= self::section('Trilha', match (true) {
            $summary->musicSkipped !== null => ['Trilha' => $summary->musicSkipped],
            $music === null => ['Trilha' => 'sem trilha (o roteiro não tem «music»)'],
            default => [
                'Trilha' => $music->reused
                    ? sprintf('%s, reaproveitada de outro vídeo do canal (sem custo)', VideoFigures::duration($music->lengthMs))
                    : sprintf('%s, %s créditos', VideoFigures::duration($music->lengthMs), UsdFormat::credits($music->credits)),
                'Custo estimado da trilha' => self::usdOr($music->estimatedCostUsd, 'sem preço vigente elevenlabs/music-credit: cadastre-o em Preços'),
            ],
        });

        $html .= self::section('Total', [
            'Custo estimado total' => self::usdOr($summary->totalEstimateUsd(), 'incompleto (falta preço de alguma parte)'),
            sprintf('Orçamento do canal (%s)', $plan->kind->label()) => UsdFormat::usd($plan->channelBudgetUsd),
            'Créditos ElevenLabs a gastar (voz + trilha)' => sprintf(
                '%s (voz %s + trilha %s)',
                UsdFormat::credits($summary->credits()),
                UsdFormat::credits($plan->credits),
                UsdFormat::credits($summary->musicCredits()),
            ),
            'Créditos da ElevenLabs' => self::credits($summary),
            'Renderizador' => $plan->renderer->label(),
        ]);

        $warnings = [];
        if ($plan->testMode) {
            $warnings[] = 'Modo teste: narração em 24 kHz e sem upload para o YouTube (o vídeo fica marcado «Teste»).';
        }
        if ($plan->concurrentVideos > 0) {
            $warnings[] = sprintf(
                'Atenção: %d vídeo(s) desta revisão ainda está(ão) em produção ou pausado(s). Produzir de novo cria outro vídeo.',
                $plan->concurrentVideos,
            );
        }
        if ($plan->tooLongScenes() !== []) {
            $warnings[] = 'Cenas longas demais para o modelo da voz (vão falhar): '.implode(', ', $plan->tooLongScenes()).'.';
        }
        if ($plan->priceProblem !== null) {
            $warnings[] = $plan->priceProblem;
        }
        if ($summary->overBudget()) {
            $warnings[] = 'O total estimado passa do orçamento do canal: a primeira etapa acima dele pausa e pede «Aprovar novo teto» na tela do vídeo.';
        }

        foreach ($warnings as $warning) {
            $html .= sprintf('<p style="margin-top: 0.75rem; color: rgb(180 83 9)">%s</p>', e($warning));
        }

        return new HtmlString($html);
    }

    /**
     * @param  array<string, string>  $rows
     */
    private static function section(string $title, array $rows): string
    {
        $html = sprintf('<h4 style="font-weight: 700; margin-top: 0.75rem">%s</h4>', e($title));
        $html .= '<dl style="display: grid; grid-template-columns: max-content 1fr; gap: 0.25rem 1rem">';

        foreach ($rows as $label => $value) {
            $html .= sprintf('<dt style="font-weight: 600">%s</dt><dd>%s</dd>', e($label), e($value));
        }

        return $html.'</dl>';
    }

    private static function usdOr(?string $amount, string $fallback): string
    {
        return $amount === null ? $fallback : UsdFormat::usd($amount, 4);
    }

    private static function thumbnail(ProductionSummary $summary): string
    {
        $plan = $summary->thumbnail;

        $with = $plan?->characterName === null ? '' : ' (com o personagem '.$plan->characterName.')';

        return match (true) {
            $plan === null && $summary->audio->kind === VideoKind::Short => 'sem thumbnail (Shorts, decisão 101)',
            $plan === null => '—',
            $plan->reused => '1'.$with.', reaproveitada de outro vídeo do canal (sem custo)',
            default => '1'.$with.', '.self::usdOr($plan->estimatedCostUsd, 'sem preço vigente'),
        };
    }

    private static function credits(ProductionSummary $summary): string
    {
        $subscription = $summary->audio->subscription;

        if ($subscription === null) {
            return 'indisponível';
        }

        $resetsAt = $subscription->resetsAt?->setTimezone((string) config('app.display_timezone'))->format('d/m/Y H:i');

        return sprintf(
            '%s usados de %s · renova em %s (horário de São Paulo)',
            UsdFormat::credits($subscription->characterCount),
            UsdFormat::credits($subscription->characterLimit),
            $resetsAt ?? '—',
        );
    }
}
