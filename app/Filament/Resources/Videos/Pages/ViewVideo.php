<?php

declare(strict_types=1);

namespace App\Filament\Resources\Videos\Pages;

use App\Domain\Audio\ApprovalNotNeeded;
use App\Domain\Audio\PauseReason;
use App\Domain\Costs\CostMath;
use App\Domain\Costs\UsdFormat;
use App\Domain\Costs\VideoBudget;
use App\Domain\Production\VideoProduction;
use App\Domain\Render\RenderAssets;
use App\Domain\Render\RenderBlocked;
use App\Domain\Render\RenderDispatchFailed;
use App\Domain\Render\RenderProduction;
use App\Domain\Render\ScenePlanException;
use App\Domain\Seo\SeoEditConflict;
use App\Domain\Seo\VideoSeo;
use App\Filament\Resources\Videos\Support\RenderFigures;
use App\Filament\Resources\Videos\Support\VideoFigures;
use App\Filament\Resources\Videos\VideoResource;
use App\Models\User;
use App\Models\Video;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use Throwable;

/**
 * Video page: status, budget, credits, SEO, every step with its media, and the approvals that resume a paused video
 * (decisions 59 and 60) — for any paused audio, image or music step ({@see VideoProduction}). «Editar SEO» saves the
 * owner's title, description and tags ({@see VideoSeo::edit()}, decision 81).
 *
 * @extends ViewRecord<Video>
 */
final class ViewVideo extends ViewRecord
{
    protected static string $resource = VideoResource::class;

    /** @var list<string>|null blockers of «Renderizar» for this request */
    private ?array $renderBlockers = null;

    /** @var list<string>|null blockers of «Renderizar também com…» for this request */
    private ?array $comparisonBlockers = null;

    protected function getHeaderActions(): array
    {
        return [
            $this->renderAction(),
            $this->compareAction(),
            $this->makeOfficialAction(),
            $this->resumeAction(),
            $this->approveBudgetAction(),
            $this->approveCreditsAction(),
            $this->editSeoAction(),
        ];
    }

    /**
     * «Renderizar» / «Renderizar de novo» (T14c, decision 91): enabled when every audio, image, music and captions
     * step is done, the renderer answers with the video's engine (HyperFrames or Remotion) and the video is a long
     * video ({@see RenderProduction::blockers()}).
     * The confirmation shows the scenes to render and to reuse, the estimated time and the disk space. Only the
     * scenes whose inputs changed are rendered again, then the assembly.
     */
    private function renderAction(): Action
    {
        return Action::make('render')
            ->label(fn (): string => app(RenderAssets::class)->final($this->video()) === null ? 'Renderizar' : 'Renderizar de novo')
            ->icon(Heroicon::OutlinedFilm)
            ->color('primary')
            ->disabled(fn (): bool => $this->renderBlockers() !== [])
            ->tooltip(fn (): ?string => $this->renderBlockers() === [] ? null : implode(' ', $this->renderBlockers()))
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedFilm)
            ->modalHeading('Renderizar o vídeo')
            ->modalDescription(fn (): string => sprintf(
                'Renderiza no %s as cenas que mudaram (as outras são reaproveitadas) e monta o vídeo final '
                .'com a narração e a trilha (−14 LUFS). O vídeo vai para «Em revisão» quando a montagem terminar.',
                $this->video()->renderer->label(),
            ))
            ->modalWidth('2xl')
            ->modalContent(function (): HtmlString {
                try {
                    return RenderFigures::summary(app(RenderProduction::class)->plan($this->video()));
                } catch (ScenePlanException $exception) {
                    return new HtmlString(sprintf('<p style="color: rgb(185 28 28)">%s</p>', e($exception->getMessage())));
                }
            })
            ->modalSubmitActionLabel('Renderizar')
            ->action(function (): void {
                try {
                    $queued = app(RenderProduction::class)->start($this->video());
                } catch (RenderBlocked $blocked) {
                    Notification::make()->danger()->title('Render não iniciado')->body(e($blocked->getMessage()))->send();

                    return;
                } catch (RenderDispatchFailed $failed) {
                    Notification::make()->danger()->title('A fila não aceitou o render')->body(e($failed->getMessage()))->persistent()->send();

                    return;
                } catch (Throwable $exception) {
                    Log::error('«Renderizar» falhou com um erro inesperado.', ['video_id' => $this->getRecord()->getKey(), 'exception' => $exception]);
                    Notification::make()->danger()->title('Render não iniciado')->body('Erro inesperado (registrado no log). Tente de novo em instantes.')->send();

                    return;
                } finally {
                    $this->renderBlockers = null;
                }

                Notification::make()->success()->title('Render na fila')
                    ->body(sprintf('%d cena(s) na fila de render; a montagem começa quando todas terminarem.', $queued))
                    ->send();
            });
    }

    /**
     * @return list<string>
     */
    private function renderBlockers(): array
    {
        return $this->renderBlockers ??= app(RenderProduction::class)->blockers($this->video());
    }

    /**
     * «Renderizar também com {outro motor}» (decision 102): the same rules as «Renderizar» for the other engine, plus
     * an up-to-date official final ({@see RenderProduction::comparisonBlockers()}). The confirmation shows the scenes
     * to render and to reuse with that engine and the estimated time. The comparison never changes the video status,
     * the official final or the upload.
     */
    private function compareAction(): Action
    {
        return Action::make('renderCompare')
            ->label(fn (): string => 'Renderizar também com '.RenderProduction::comparisonEngine($this->video())->label())
            ->icon(Heroicon::OutlinedSquare2Stack)
            ->color('gray')
            ->disabled(fn (): bool => $this->comparisonBlockers() !== [])
            ->tooltip(fn (): ?string => $this->comparisonBlockers() === [] ? null : implode(' ', $this->comparisonBlockers()))
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedSquare2Stack)
            ->modalHeading(fn (): string => 'Renderizar também com '.RenderProduction::comparisonEngine($this->video())->label())
            ->modalDescription(fn (): string => sprintf(
                'Renderiza as cenas com o %s (as já renderizadas com ele são reaproveitadas) e monta um vídeo de comparação com a mesma '
                .'narração, trilha e montagem. O vídeo oficial (%s), o status e o upload não mudam.',
                RenderProduction::comparisonEngine($this->video())->label(),
                $this->video()->renderer->label(),
            ))
            ->modalWidth('2xl')
            ->modalContent(function (): HtmlString {
                $video = $this->video();

                try {
                    return RenderFigures::summary(app(RenderProduction::class)->plan($video, RenderProduction::comparisonEngine($video)));
                } catch (ScenePlanException $exception) {
                    return new HtmlString(sprintf('<p style="color: rgb(185 28 28)">%s</p>', e($exception->getMessage())));
                }
            })
            ->modalSubmitActionLabel('Renderizar a comparação')
            ->action(function (): void {
                try {
                    $queued = app(RenderProduction::class)->startComparison($this->video());
                } catch (RenderBlocked $blocked) {
                    Notification::make()->danger()->title('Comparação não iniciada')->body(e($blocked->getMessage()))->send();

                    return;
                } catch (RenderDispatchFailed $failed) {
                    Notification::make()->danger()->title('A fila não aceitou o render')->body(e($failed->getMessage()))->persistent()->send();

                    return;
                } catch (Throwable $exception) {
                    Log::error('«Renderizar também com» falhou com um erro inesperado.', ['video_id' => $this->getRecord()->getKey(), 'exception' => $exception]);
                    Notification::make()->danger()->title('Comparação não iniciada')->body('Erro inesperado (registrado no log). Tente de novo em instantes.')->send();

                    return;
                } finally {
                    $this->comparisonBlockers = null;
                    $this->renderBlockers = null;
                }

                Notification::make()->success()->title('Comparação na fila')
                    ->body(sprintf('%d cena(s) na fila de render; a montagem da comparação começa quando todas terminarem.', $queued))
                    ->send();
            });
    }

    /**
     * «Tornar oficial» (decision 102): shown when there is a comparison final. The comparison's engine becomes the
     * video's renderer and the two finals swap ({@see RenderProduction::makeOfficial()}).
     */
    private function makeOfficialAction(): Action
    {
        return Action::make('makeOfficial')
            ->label('Tornar oficial')
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->color('gray')
            ->visible(fn (): bool => app(RenderAssets::class)->comparison($this->video()) !== null)
            ->disabled(fn (): bool => app(RenderProduction::class)->officialBlockers($this->video()) !== [])
            ->tooltip(function (): ?string {
                $blockers = app(RenderProduction::class)->officialBlockers($this->video());

                return $blockers === [] ? null : implode(' ', $blockers);
            })
            ->requiresConfirmation()
            ->modalHeading('Tornar a comparação oficial')
            ->modalDescription(function (): string {
                $video = $this->video();
                $comparison = app(RenderAssets::class)->comparison($video);
                $engine = $comparison === null ? RenderProduction::comparisonEngine($video) : RenderAssets::engine($comparison);
                $stale = $comparison !== null && app(RenderProduction::class)->finalIsStale($video, $comparison);

                return ($stale ? RenderProduction::STALE_COMPARISON.' ' : '').sprintf(
                    'O vídeo de comparação (%s) passa a ser o vídeo final e o %s passa a ser o renderizador deste vídeo. O final atual (%s) '
                    .'fica como comparação. Um vídeo «Em produção» vai para «Em revisão»; outro status não muda.',
                    $engine->label(),
                    $engine->label(),
                    $video->renderer->label(),
                );
            })
            ->modalSubmitActionLabel('Tornar oficial')
            ->action(function (): void {
                try {
                    $engine = app(RenderProduction::class)->makeOfficial($this->video());
                } catch (RenderBlocked $blocked) {
                    Notification::make()->danger()->title('Nada foi trocado')->body(e($blocked->getMessage()))->send();

                    return;
                } finally {
                    $this->renderBlockers = null;
                    $this->comparisonBlockers = null;
                }

                Notification::make()->success()->title('Renderizador oficial: '.$engine->label())
                    ->body('O vídeo de comparação agora é o vídeo final.')
                    ->send();
            });
    }

    /**
     * @return list<string>
     */
    private function comparisonBlockers(): array
    {
        return $this->comparisonBlockers ??= app(RenderProduction::class)->comparisonBlockers($this->video());
    }

    /**
     * «Retomar» (T09b M3, T14d M1): shown while a step is paused, or a paid step has no job that will pick it up
     * (lost dispatch, or refused by the queue at «Produzir»). Queues those again, then checks both gates and resumes
     * the paused steps without an approval when they pass now (budget raised in the channel, credits renewed…).
     */
    private function resumeAction(): Action
    {
        return Action::make('resume')
            ->label('Retomar')
            ->icon(Heroicon::OutlinedPlay)
            ->color('gray')
            ->visible(function (): bool {
                $production = app(VideoProduction::class);
                $video = $this->video();

                return $production->isPaused($video) || $production->hasStuckSteps($video);
            })
            ->requiresConfirmation()
            ->modalHeading('Retomar o vídeo')
            ->modalDescription('Põe de volta na fila as etapas paradas sem job (por exemplo, quando a fila estava indisponível). '
                .'Depois confere de novo o orçamento e os créditos da ElevenLabs: se os dois cobrirem as etapas pausadas '
                .'(áudio, imagens, trilha), elas voltam para a fila sem registrar aprovação.')
            ->modalSubmitActionLabel('Conferir e retomar')
            ->action(function (): void {
                $attempt = app(VideoProduction::class)->resumeWithoutApproval($this->video());

                if (! $attempt->resumed) {
                    Notification::make()->warning()->title('Ainda não dá para retomar')
                        ->body(implode('<br>', array_map(static fn (string $reason): string => e($reason), $attempt->reasons)))
                        ->send();

                    return;
                }

                Notification::make()->success()->title('Vídeo retomado')
                    ->body(sprintf('%d etapa(s) voltaram para a fila.', $attempt->queued))
                    ->send();
            });
    }

    /**
     * «Aprovar novo teto»: shown while a step (audio, image or music) is paused by the budget gate.
     */
    private function approveBudgetAction(): Action
    {
        return Action::make('approveBudget')
            ->label('Aprovar novo teto')
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('warning')
            ->visible(fn (): bool => app(VideoProduction::class)->isPausedFor($this->video(), PauseReason::Budget))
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
            ->fillForm(fn (): array => ['limit_usd' => app(VideoProduction::class)->suggestedLimit($this->video())])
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
                    app(VideoProduction::class)->approveBudget($this->video(), (string) $data['limit_usd'], $this->user(), self::note($data));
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

                Notification::make()->success()->title('Novo teto aprovado: '.UsdFormat::usd((string) $data['limit_usd']))->body('As etapas pausadas voltaram para a fila.')->send();
                $this->video();
            });
    }

    /**
     * «Liberar créditos extras»: shown while an audio or music step is paused by the ElevenLabs quota gate.
     */
    private function approveCreditsAction(): Action
    {
        return Action::make('approveCredits')
            ->label('Liberar créditos extras')
            ->icon(Heroicon::OutlinedSparkles)
            ->color('warning')
            ->visible(fn (): bool => app(VideoProduction::class)->isPausedFor($this->video(), PauseReason::Quota))
            ->disabled(fn (): bool => app(VideoProduction::class)->quotaNeed($this->video())->quota === null)
            ->tooltip(fn (): ?string => app(VideoProduction::class)->quotaNeed($this->video())->quota === null
                ? 'A conta da ElevenLabs está indisponível ou não informou a renovação do ciclo: verifique o plano.'
                : null)
            ->modalHeading('Liberar créditos extras da ElevenLabs')
            ->modalDescription(function (): string {
                $need = app(VideoProduction::class)->quotaNeed($this->video());
                $check = $need->check;

                return $check === null ? '' : sprintf(
                    'O excedente é cobrado à parte e vale para todos os vídeos até a renovação do ciclo (%s). '
                    .'Usados %s de %s, extras já aprovados %s; as etapas pausadas (voz e trilha) e as em geração precisam de %s; faltam %s.',
                    $need->quota?->resetsAt->setTimezone((string) config('app.display_timezone'))->format('d/m/Y H:i') ?? '—',
                    UsdFormat::credits($check->used),
                    UsdFormat::credits($check->limit),
                    UsdFormat::credits($check->approvedExtra),
                    UsdFormat::credits($need->credits),
                    UsdFormat::credits($check->shortfall),
                );
            })
            ->fillForm(fn (): array => ['extra_credits' => max(1, app(VideoProduction::class)->quotaNeed($this->video())->shortfall())])
            ->schema([
                TextInput::make('extra_credits')
                    ->label('Créditos extras')
                    ->integer()
                    ->required()
                    ->minValue(fn (): int => max(1, app(VideoProduction::class)->quotaNeed($this->video())->shortfall()))
                    ->maxValue(4_294_967_295),
                Textarea::make('note')
                    ->label('Observação')
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->modalSubmitActionLabel('Liberar e retomar')
            ->action(function (array $data): void {
                try {
                    app(VideoProduction::class)->approveQuota($this->video(), (int) $data['extra_credits'], $this->user(), self::note($data));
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

                Notification::make()->success()->title('Créditos extras liberados: '.UsdFormat::credits((int) $data['extra_credits']))->body('As etapas pausadas voltaram para a fila.')->send();
                $this->video();
            });
    }

    /**
     * «Editar SEO» (decision 81): the owner's title, description and tags, with counters as YouTube counts them
     * ({@see VideoFigures::titleCounter()} and siblings). Nothing is truncated (decision 83): over a limit is a warning shown on the page; the upload
     * (Phase 5) refuses it. After an edit, new audio only refreshes the chapters block of the description. The form
     * carries the fingerprint of the chapters block it was filled with: when new audio changed the block while the
     * form was open, the save is refused (T14d L5).
     */
    private function editSeoAction(): Action
    {
        return Action::make('editSeo')
            ->label('Editar SEO')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->visible(fn (): bool => is_array($this->video()->getAttribute('seo')))
            ->modalHeading('Editar o SEO do vídeo')
            ->modalDescription('Título, descrição e tags enviados ao YouTube. Depois de editar, um áudio novo só atualiza o bloco de capítulos da descrição.')
            ->modalWidth('3xl')
            ->fillForm(function (): array {
                $seo = $this->video()->getAttribute('seo');
                $seo = is_array($seo) ? $seo : [];

                return [
                    'title' => is_string($seo['title'] ?? null) ? $seo['title'] : '',
                    'description' => is_string($seo['description'] ?? null) ? $seo['description'] : '',
                    'tags' => is_array($seo['tags'] ?? null) ? array_values(array_filter($seo['tags'], is_string(...))) : [],
                    'chapters_hash' => VideoSeo::chaptersHash($seo),
                ];
            })
            ->schema([
                Hidden::make('chapters_hash'),
                TextInput::make('title')
                    ->label('Título')
                    ->required()
                    ->live(debounce: 500)
                    ->hint(fn (?string $state): string => VideoFigures::titleCounter((string) $state)),
                Textarea::make('description')
                    ->label('Descrição')
                    ->rows(14)
                    ->live(debounce: 500)
                    ->hint(fn (?string $state): string => VideoFigures::descriptionCounter((string) $state)),
                TagsInput::make('tags')
                    ->label('Tags')
                    ->live()
                    ->hint(fn (mixed $state): string => VideoFigures::tagsCounter(is_array($state) ? array_values(array_filter($state, is_string(...))) : [])),
            ])
            ->modalSubmitActionLabel('Salvar SEO')
            ->action(function (array $data): void {
                $tags = is_array($data['tags'] ?? null) ? array_values(array_filter($data['tags'], is_string(...))) : [];
                $hash = $data['chapters_hash'] ?? null;

                try {
                    app(VideoSeo::class)->edit(
                        $this->video(),
                        (string) ($data['title'] ?? ''),
                        (string) ($data['description'] ?? ''),
                        $tags,
                        // A form without the field (never filled by this page) is refused like a stale one.
                        is_string($hash) ? $hash : '',
                    );
                } catch (SeoEditConflict $conflict) {
                    Notification::make()->danger()->title('SEO não salvo')->body(e($conflict->getMessage()))->send();

                    return;
                } catch (InvalidArgumentException) {
                    Notification::make()->danger()->title('SEO não salvo')->body('O título não pode ficar vazio.')->send();

                    return;
                }

                Notification::make()->success()->title('SEO salvo')->send();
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
