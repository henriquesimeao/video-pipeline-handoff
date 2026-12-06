<?php

declare(strict_types=1);

namespace App\Filament\Resources\Videos\Schemas;

use App\Domain\Costs\UsdFormat;
use App\Domain\Thumbnails\ThumbnailAssets;
use App\Domain\Thumbnails\ThumbnailBusy;
use App\Domain\Thumbnails\ThumbnailProduction;
use App\Domain\Thumbnails\ThumbnailRefused;
use App\Domain\Thumbnails\ThumbnailScript;
use App\Enums\PipelineStepStatus;
use App\Enums\ThumbnailLayout;
use App\Filament\Resources\Videos\Support\ThumbnailFigures;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use Throwable;

/**
 * «Thumbnail» on the video page (decision 99): the three options with the chosen one marked, and the actions
 * «Escolher» (one per option), «Editar texto» (recomposes only, no cost) and «Refazer arte» (a new Gemini art, with
 * its estimate). Disabled while the art or the options are being made ({@see ThumbnailProduction::isBusy()}).
 * «Tentar de novo» on a failed step is in the steps table.
 */
final class ThumbnailSection
{
    /** Key of the actions component (tests: `TestAction::make(…)->schemaComponent(ACTIONS_KEY, 'infolist')`). */
    public const string ACTIONS_KEY = 'thumbnailActions';

    public static function make(): Section
    {
        return Section::make('Thumbnail')
            ->description('Uma arte do Gemini (sem texto) composta em 3 layouts com o texto e as cores do canal (decisão 99). '
                .'A escolhida vai com o vídeo no upload; PNG 1280×720 (JPEG quando passa de 2 MB).')
            ->columnSpanFull()
            ->visible(fn (Video $record): bool => ThumbnailProduction::appliesTo($record) || self::step($record) !== null)
            ->schema([
                TextEntry::make('thumbnail_options')
                    ->hiddenLabel()
                    ->state(fn (Video $record): HtmlString|string => ThumbnailFigures::options($record)),
                Actions::make([
                    ...array_map(self::chooseAction(...), ThumbnailLayout::cases()),
                    self::editTextAction(),
                    self::redoArtAction(),
                ])->key(self::ACTIONS_KEY),
            ]);
    }

    private static function chooseAction(ThumbnailLayout $layout): Action
    {
        return Action::make('chooseThumbnail'.ucfirst($layout->value))
            ->label('Escolher: '.$layout->label())
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (Video $record): bool => self::option($record, $layout) !== null)
            ->disabled(fn (Video $record): bool => self::busy($record) || self::option($record, $layout)?->getKey() === $record->thumbnail_asset_id)
            ->tooltip(fn (Video $record): ?string => self::busy($record) ? ThumbnailBusy::MESSAGE : null)
            ->action(function (Video $record) use ($layout): void {
                $option = self::option($record, $layout);

                self::run($record, 'Thumbnail não escolhida', function () use ($record, $option, $layout): void {
                    if ($option === null) {
                        throw new ThumbnailRefused('Esta opção de thumbnail não existe mais: atualize a página.');
                    }

                    app(ThumbnailProduction::class)->choose($record, (string) $option->getKey());
                    Notification::make()->success()->title('Thumbnail escolhida: '.$layout->label())->send();
                });
            });
    }

    private static function editTextAction(): Action
    {
        return Action::make('editThumbnailText')
            ->label('Editar texto')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->visible(fn (Video $record): bool => self::step($record) !== null)
            ->disabled(fn (Video $record): bool => self::busy($record) || self::step($record)?->status !== PipelineStepStatus::Done
                || app(ThumbnailAssets::class)->usableArt($record) === null)
            ->tooltip(fn (Video $record): ?string => self::busy($record) ? ThumbnailBusy::MESSAGE : null)
            ->modalHeading('Editar o texto da thumbnail')
            ->modalDescription('Recompõe as 3 opções com o novo texto e a mesma arte, sem custo. A escolhida continua no mesmo layout.')
            ->fillForm(fn (Video $record): array => ['text' => self::currentText($record)])
            ->schema([
                TextInput::make('text')
                    ->label('Texto')
                    ->required()
                    ->maxLength(ThumbnailScript::MAX_EDITED_TEXT)
                    ->live(debounce: 300)
                    ->hint(fn (?string $state): string => sprintf('%d / %d caracteres', mb_strlen(trim((string) $state)), ThumbnailScript::MAX_EDITED_TEXT)),
            ])
            ->modalSubmitActionLabel('Recompor')
            ->action(function (Video $record, array $data): void {
                self::run($record, 'Texto não alterado', function () use ($record, $data): void {
                    $step = self::step($record) ?? throw new InvalidArgumentException('Este vídeo não tem etapa de thumbnail.');
                    app(ThumbnailProduction::class)->editText($step, (string) ($data['text'] ?? ''));
                    Notification::make()->success()->title('Recompondo a thumbnail…')->body('As 3 opções aparecem em instantes, sem custo.')->send();
                });
            });
    }

    private static function redoArtAction(): Action
    {
        return Action::make('redoThumbnailArt')
            ->label('Refazer arte')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            ->visible(fn (Video $record): bool => in_array(self::step($record)?->status, [PipelineStepStatus::Done, PipelineStepStatus::Failed], true))
            ->disabled(fn (Video $record): bool => self::busy($record))
            ->tooltip(fn (Video $record): ?string => self::busy($record) ? ThumbnailBusy::MESSAGE : null)
            ->requiresConfirmation()
            ->modalHeading('Refazer a arte da thumbnail')
            ->modalDescription(function (Video $record): string {
                $step = self::step($record);
                $estimate = $step === null ? null : app(ThumbnailProduction::class)->redoEstimate($step);

                return 'Gera uma arte nova no Gemini, sem reaproveitar, e recompõe as 3 opções com o texto atual. '
                    .($estimate === null ? 'Custo estimado: sem preço vigente.' : 'Custo estimado: '.UsdFormat::usd($estimate, 4).'.');
            })
            ->modalSubmitActionLabel('Refazer arte')
            ->action(function (Video $record): void {
                self::run($record, 'Arte não refeita', function () use ($record): void {
                    $step = self::step($record) ?? throw new InvalidArgumentException('Este vídeo não tem etapa de thumbnail.');
                    app(ThumbnailProduction::class)->redoArt($step);
                    Notification::make()->success()->title('Arte da thumbnail na fila')->body('As 3 opções são recompostas quando a arte ficar pronta.')->send();
                });
            });
    }

    /**
     * Runs an action and always answers with a notification, never a 500.
     *
     * @param  Closure(): void  $action
     */
    private static function run(Video $record, string $refused, Closure $action): void
    {
        try {
            $action();
        } catch (ThumbnailBusy|ThumbnailRefused $exception) {
            Notification::make()->warning()->title($refused)->body(e($exception->getMessage()))->send();
        } catch (InvalidArgumentException) {
            Notification::make()->warning()->title($refused)->body('A etapa mudou de status enquanto a página estava aberta: atualize a página.')->send();
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->danger()->title($refused)->body('Erro inesperado (registrado no log); a fila pode estar indisponível. Tente de novo em instantes.')->send();
        } finally {
            $record->refresh();
        }
    }

    private static function step(Video $video): ?PipelineStep
    {
        return app(ThumbnailProduction::class)->step($video);
    }

    private static function busy(Video $video): bool
    {
        $step = self::step($video);

        return $step !== null && app(ThumbnailProduction::class)->isBusy($step);
    }

    private static function option(Video $video, ThumbnailLayout $layout): ?Asset
    {
        foreach (app(ThumbnailAssets::class)->options($video) as $option) {
            if (ThumbnailAssets::layoutOf($option) === $layout) {
                return $option;
            }
        }

        return null;
    }

    private static function currentText(Video $video): string
    {
        $step = self::step($video);
        $pending = $step === null ? null : ThumbnailProduction::pendingText((string) $step->getKey());
        $options = app(ThumbnailAssets::class)->options($video);
        $text = $options === [] ? null : ThumbnailAssets::textOf($options[0]);

        return mb_substr($pending ?? $text['text'] ?? ThumbnailScript::for($video)->defaultText(), 0, ThumbnailScript::MAX_EDITED_TEXT);
    }
}
