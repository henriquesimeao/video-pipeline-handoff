<?php

declare(strict_types=1);

namespace App\Filament\Resources\Videos\Support;

use App\Domain\Thumbnails\ThumbnailAssets;
use App\Domain\Thumbnails\ThumbnailProduction;
use App\Domain\Visuals\SceneImageAssets;
use App\Enums\PipelineStepStatus;
use App\Http\Controllers\AssetMediaController;
use App\Models\Asset;
use App\Models\Video;
use Illuminate\Support\HtmlString;

/**
 * The «Thumbnail» section of the video page (decision 99): the state of the step and the three options as images
 * (through the authenticated media route, never a disk path), the chosen one marked. Every value is escaped.
 */
final class ThumbnailFigures
{
    public static function options(Video $video): HtmlString|string
    {
        $production = app(ThumbnailProduction::class);
        $step = $production->step($video);

        if ($step === null) {
            return 'Este vídeo não tem etapa de thumbnail (foi produzido antes da T15).';
        }

        $status = match (true) {
            $step->status === PipelineStepStatus::Paused => (string) $step->error,
            $step->status === PipelineStepStatus::Failed => 'Falhou: '.$step->error,
            $production->isBusy($step) && in_array($step->status, [PipelineStepStatus::Pending, PipelineStepStatus::Running], true) => 'Gerando a arte no Gemini…',
            $production->isComposing($step) => 'Compondo as 3 opções…',
            default => null,
        };

        $html = $status === null ? '' : sprintf('<p style="margin-bottom: 0.5rem; color: rgb(180 83 9)">%s</p>', e($status));
        $options = app(ThumbnailAssets::class)->options($video);

        if ($options === []) {
            return new HtmlString($html.'<p>As opções aparecem aqui quando a arte e a composição terminarem.</p>');
        }

        $html .= '<div style="display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 1rem">';
        foreach ($options as $option) {
            $html .= self::option($option, $option->getKey() === $video->thumbnail_asset_id);
        }
        $html .= '</div>';

        $text = ThumbnailAssets::textOf($options[0]);
        if ($text !== null) {
            $html .= sprintf(
                '<p style="margin-top: 0.75rem">Texto: <strong>%s</strong> <small>(%s)</small></p>',
                e($text['text']),
                e(match ($text['source']) {
                    ThumbnailAssets::TEXT_EDITED => 'editado no painel',
                    ThumbnailAssets::TEXT_FROM_TITLE => 'título do vídeo',
                    default => 'seo.thumbnail.text do roteiro',
                }),
            );
        }

        if ($video->thumbnail_asset_id === null) {
            $html .= '<p style="margin-top: 0.25rem; color: rgb(180 83 9)">Nenhuma escolhida ainda: o upload exige uma thumbnail escolhida.</p>';
        }

        return new HtmlString($html);
    }

    private static function option(Asset $option, bool $chosen): string
    {
        $layout = ThumbnailAssets::layoutOf($option);
        $meta = SceneImageAssets::meta($option);
        $url = e(AssetMediaController::url($option));
        $label = $layout?->label() ?? 'Opção';
        $size = is_int($meta['bytes'] ?? null) ? number_format($meta['bytes'] / 1024, 0, ',', '.').' KB' : '';
        $format = ($meta['mime'] ?? null) === 'image/jpeg' ? 'JPEG' : 'PNG';

        return sprintf(
            '<figure style="margin: 0"><a href="%s" target="_blank" rel="noopener noreferrer"><img src="%s" alt="%s" loading="lazy" '
            .'style="width: 100%%; border-radius: 0.375rem; %s"></a><figcaption style="margin-top: 0.25rem; font-size: 0.875rem">'
            .'%s%s <small>· %s %s</small></figcaption></figure>',
            $url,
            $url,
            e('Thumbnail: '.$label),
            $chosen ? 'outline: 4px solid rgb(22 163 74); outline-offset: 2px' : 'outline: 1px solid rgb(209 213 219)',
            e($label),
            $chosen ? ' <strong style="color: rgb(22 163 74)">✓ escolhida</strong>' : '',
            e($format),
            e($size),
        );
    }
}
