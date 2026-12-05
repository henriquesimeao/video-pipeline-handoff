<?php

declare(strict_types=1);

namespace App\Filament\Resources\Videos\Pages;

use App\Domain\Audio\ApprovalNotNeeded;
use App\Domain\Audio\AudioProduction;
use App\Domain\Audio\PauseReason;
use App\Domain\Costs\CostMath;
use App\Domain\Costs\UsdFormat;
use App\Domain\Costs\VideoBudget;
use App\Filament\Resources\Videos\VideoResource;
use App\Models\User;
use App\Models\Video;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/**
 * Video page: status, budget, credits, steps per scene, players, and the approvals that resume a paused video
 * (decisions 59 and 60).
 *
 * @extends ViewRecord<Video>
 */
final class ViewVideo extends ViewRecord
{
    protected static string $resource = VideoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->resumeAction(),
            $this->approveBudgetAction(),
            $this->approveCreditsAction(),
        ];
    }

    /**
     * «Retomar» (T09b M3): shown while a scene is paused; checks both gates again and resumes without an approval
     * when they pass now (budget raised in the channel, credits renewed…).
     */
    private function resumeAction(): Action
    {
        return Action::make('resume')
            ->label('Retomar')
            ->icon(Heroicon::OutlinedPlay)
            ->color('gray')
            ->visible(fn (): bool => app(AudioProduction::class)->isPaused($this->video()))
            ->requiresConfirmation()
            ->modalHeading('Retomar o vídeo')
            ->modalDescription('Confere de novo o orçamento e os créditos da ElevenLabs agora. Se os dois cobrirem as cenas pausadas, '
                .'elas voltam para a fila sem registrar aprovação.')
            ->modalSubmitActionLabel('Conferir e retomar')
            ->action(function (): void {
                $attempt = app(AudioProduction::class)->resumeWithoutApproval($this->video());

                if (! $attempt->resumed) {
                    Notification::make()->warning()->title('Ainda não dá para retomar')
                        ->body(implode('<br>', array_map(static fn (string $reason): string => e($reason), $attempt->reasons)))
                        ->send();

                    return;
                }

                Notification::make()->success()->title('Vídeo retomado')
                    ->body(sprintf('%d cena(s) voltaram para a fila.', $attempt->queued))
                    ->send();
            });
    }

    /**
     * «Aprovar novo teto»: shown while a scene is paused by the budget gate.
     */
    private function approveBudgetAction(): Action
    {
        return Action::make('approveBudget')
            ->label('Aprovar novo teto')
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('warning')
            ->visible(fn (): bool => app(AudioProduction::class)->isPausedFor($this->video(), PauseReason::Budget))
            ->modalHeading('Aprovar novo teto do vídeo')
            ->modalDescription(function (): string {
                $check = app(VideoBudget::class)->check($this->video(), '0');

                return sprintf(
                    'Previsto: %s (gasto %s + etapas pendentes %s). Limite atual: %s. O vídeo só pausa de novo acima do novo teto.',
                    UsdFormat::usd($check->projectedTotalUsd, 4),
                    UsdFormat::usd($check->spentUsd, 4),
                    UsdFormat::usd($check->pendingEstimateUsd, 4),
                    UsdFormat::usd($check->limitUsd),
                );
            })
            ->fillForm(fn (): array => ['limit_usd' => app(AudioProduction::class)->suggestedLimit($this->video())])
            ->schema([
                TextInput::make('limit_usd')
                    ->label('Novo teto')
                    ->prefix('US$')
                    ->required()
                    ->rule('regex:/^\d{1,6}(\.\d{1,2})?$/')
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        $projected = app(VideoBudget::class)->check($this->video(), '0')->projectedTotalUsd;

                        if (is_string($value) && preg_match('/^\d{1,6}(\.\d{1,2})?$/', $value) === 1 && CostMath::compare($value, $projected) < 0) {
                            $fail(sprintf('O teto deve ser ao menos o total previsto (%s).', UsdFormat::usd($projected, 4)));
                        }
                    })
                    ->validationMessages(['regex' => 'Use um valor em dólares com até 2 casas decimais, ex.: 25.50.']),
                Textarea::make('note')
                    ->label('Observação')
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->modalSubmitActionLabel('Aprovar e retomar')
            ->action(function (array $data): void {
                try {
                    app(AudioProduction::class)->approveBudget($this->video(), (string) $data['limit_usd'], $this->user(), self::note($data));
                } catch (ApprovalNotNeeded $notNeeded) {
                    Notification::make()->info()->title('Já aprovado')->body(e($notNeeded->getMessage()))->send();

                    return;
                } catch (InvalidArgumentException $exception) {
                    Notification::make()->danger()->title('Teto não aprovado')->body(e($exception->getMessage()))->send();

                    return;
                } catch (LockTimeoutException) {
                    Notification::make()->warning()->title('Teto não aprovado')->body('Outra aprovação deste vídeo está em andamento: tente de novo em instantes.')->send();

                    return;
                }

                Notification::make()->success()->title('Novo teto aprovado: '.UsdFormat::usd((string) $data['limit_usd']))->body('As cenas pausadas voltaram para a fila.')->send();
                $this->video();
            });
    }

    /**
     * «Liberar créditos extras»: shown while a scene is paused by the ElevenLabs quota gate.
     */
    private function approveCreditsAction(): Action
    {
        return Action::make('approveCredits')
            ->label('Liberar créditos extras')
            ->icon(Heroicon::OutlinedSparkles)
            ->color('warning')
            ->visible(fn (): bool => app(AudioProduction::class)->isPausedFor($this->video(), PauseReason::Quota))
            ->disabled(fn (): bool => app(AudioProduction::class)->quotaNeed($this->video())->quota === null)
            ->tooltip(fn (): ?string => app(AudioProduction::class)->quotaNeed($this->video())->quota === null
                ? 'A conta da ElevenLabs está indisponível ou não informou a renovação do ciclo: verifique o plano.'
                : null)
            ->modalHeading('Liberar créditos extras da ElevenLabs')
            ->modalDescription(function (): string {
                $need = app(AudioProduction::class)->quotaNeed($this->video());
                $check = $need->check;

                return $check === null ? '' : sprintf(
                    'O excedente é cobrado à parte e vale para todos os vídeos até a renovação do ciclo (%s). '
                    .'Usados %s de %s, extras já aprovados %s; as cenas pausadas precisam de %s; faltam %s.',
                    $need->quota?->resetsAt->setTimezone((string) config('app.display_timezone'))->format('d/m/Y H:i') ?? '—',
                    UsdFormat::credits($check->used),
                    UsdFormat::credits($check->limit),
                    UsdFormat::credits($check->approvedExtra),
                    UsdFormat::credits($need->credits),
                    UsdFormat::credits($check->shortfall),
                );
            })
            ->fillForm(fn (): array => ['extra_credits' => max(1, app(AudioProduction::class)->quotaNeed($this->video())->shortfall())])
            ->schema([
                TextInput::make('extra_credits')
                    ->label('Créditos extras')
                    ->integer()
                    ->required()
                    ->minValue(fn (): int => max(1, app(AudioProduction::class)->quotaNeed($this->video())->shortfall()))
                    ->maxValue(4_294_967_295),
                Textarea::make('note')
                    ->label('Observação')
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->modalSubmitActionLabel('Liberar e retomar')
            ->action(function (array $data): void {
                try {
                    app(AudioProduction::class)->approveQuota($this->video(), (int) $data['extra_credits'], $this->user(), self::note($data));
                } catch (ApprovalNotNeeded $notNeeded) {
                    Notification::make()->info()->title('Já aprovado')->body(e($notNeeded->getMessage()))->send();

                    return;
                } catch (InvalidArgumentException $exception) {
                    Notification::make()->danger()->title('Créditos não liberados')->body(e($exception->getMessage()))->send();

                    return;
                } catch (LockTimeoutException) {
                    Notification::make()->warning()->title('Créditos não liberados')->body('Outra liberação de créditos está em andamento: tente de novo em instantes.')->send();

                    return;
                }

                Notification::make()->success()->title('Créditos extras liberados: '.UsdFormat::credits((int) $data['extra_credits']))->body('As cenas pausadas voltaram para a fila.')->send();
                $this->video();
            });
    }

    private function video(): Video
    {
        /** @var Video $video */
        $video = $this->getRecord();

        return $video->refresh();
    }

    private function user(): User
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            abort(403);
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function note(array $data): ?string
    {
        $note = $data['note'] ?? null;

        return is_string($note) && trim($note) !== '' ? trim($note) : null;
    }
}
