<?php

declare(strict_types=1);

namespace App\Filament\Resources\Scripts\Actions;

use App\Domain\Audio\AudioProduction;
use App\Domain\Audio\ProductionBlocked;
use App\Domain\Audio\ProductionPlan;
use App\Domain\Costs\UsdFormat;
use App\Filament\Resources\Videos\VideoResource;
use App\Models\ScriptRevision;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Livewire\Component;

/**
 * «Produzir» (decision 49): starts the long video (or the Short of a short script) of the selected revision.
 * Disabled, with the reasons as tooltip, while {@see AudioProduction::blockers()} is not empty. The confirmation
 * shows what will be sent and spent before anything is paid for.
 */
final class ProduceAction
{
    /**
     * @param  Closure(): ?ScriptRevision  $revision  the revision shown on the page
     */
    public static function make(Closure $revision): Action
    {
        $blockers = static function () use ($revision): array {
            $selected = $revision();

            return $selected === null ? [] : app(AudioProduction::class)->blockers($selected);
        };

        return Action::make('produce')
            ->label(fn (): string => sprintf('Produzir (revisão %d)', $revision()->revision ?? 0))
            ->icon(Heroicon::OutlinedPlay)
            ->color('primary')
            ->visible(fn (): bool => $revision() !== null)
            ->disabled(fn (): bool => $blockers() !== [])
            ->tooltip(fn (): ?string => $blockers() === [] ? null : implode(' ', $blockers()))
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedPlay)
            ->modalHeading(fn (): string => sprintf('Produzir a revisão %d', $revision()->revision ?? 0))
            ->modalDescription('Gera o áudio de cada cena na ElevenLabs (com custo) e depois as legendas.')
            ->modalWidth('2xl')
            ->modalContent(function () use ($revision): ?HtmlString {
                $selected = $revision();

                return $selected === null ? null : self::summary(app(AudioProduction::class)->plan($selected));
            })
            ->modalSubmitActionLabel('Produzir')
            ->action(function (Component $livewire) use ($revision): void {
                $selected = $revision();
                if ($selected === null) {
                    return;
                }

                try {
                    $video = app(AudioProduction::class)->start($selected);
                } catch (ProductionBlocked $blocked) {
                    Notification::make()->danger()->title('Não foi possível produzir')->body(e($blocked->getMessage()))->send();

                    return;
                }

                Notification::make()->success()->title('Produção iniciada')->body('O áudio das cenas está na fila.')->send();
                $livewire->redirect(VideoResource::getUrl('view', ['record' => $video]));
            });
    }

    /**
     * The numbers of the confirmation, every value escaped.
     */
    public static function summary(ProductionPlan $plan): HtmlString
    {
        $rows = [
            'Cenas' => sprintf('%d (%d com áudio reaproveitado, sem custo)', count($plan->scenes), $plan->reusedScenes),
            'Caracteres a enviar (com audio tags)' => UsdFormat::credits($plan->characters),
            'Créditos a gastar' => UsdFormat::credits($plan->credits),
            'Custo estimado' => $plan->estimatedCostUsd !== null ? UsdFormat::usd($plan->estimatedCostUsd, 4) : (string) $plan->priceProblem,
            sprintf('Orçamento do canal (%s)', $plan->kind->label()) => UsdFormat::usd($plan->channelBudgetUsd),
            'Créditos da ElevenLabs' => self::credits($plan),
            'Renderizador' => $plan->renderer->label(),
        ];

        $html = '<dl style="display: grid; grid-template-columns: max-content 1fr; gap: 0.25rem 1rem">';
        foreach ($rows as $label => $value) {
            $html .= sprintf('<dt style="font-weight: 600">%s</dt><dd>%s</dd>', e($label), e($value));
        }
        $html .= '</dl>';

        $warnings = [];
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

        foreach ($warnings as $warning) {
            $html .= sprintf('<p style="margin-top: 0.75rem; color: rgb(180 83 9)">%s</p>', e($warning));
        }

        return new HtmlString($html);
    }

    private static function credits(ProductionPlan $plan): string
    {
        $subscription = $plan->subscription;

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
