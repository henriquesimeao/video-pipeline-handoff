<?php

declare(strict_types=1);

namespace App\Filament\Resources\Videos\Support;

use App\Domain\Render\RenderAssets;
use App\Domain\Render\RenderErrorMessage;
use App\Domain\Render\RenderPlan;
use App\Domain\Render\RenderProduction;
use App\Domain\Render\RenderSteps;
use App\Enums\AssetType;
use App\Enums\PipelineStepStatus;
use App\Http\Controllers\AssetMediaController;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Support\HtmlString;

/**
 * HTML of the render part of the video page (T14c): the «Renderizar» confirmation, the assembly status, the final
 * player with its figures, and the per-scene table. Every value is escaped; media go through the authenticated media
 * route (never a disk path).
 */
final class RenderFigures
{
    public const string STALE = 'Vídeo final desatualizado: renderize de novo (o áudio, uma imagem ou outra entrada mudou depois do render).';

    public static function summary(RenderPlan $plan): HtmlString
    {
        $rows = [
            'Cenas' => sprintf('%d no total', $plan->sceneCount()),
            'A renderizar' => sprintf('%d (%s de vídeo)', $plan->toRenderCount(), VideoFigures::duration((int) round($plan->secondsToRender() * 1000))),
            'Reaproveitadas (sem render)' => (string) $plan->reusedCount(),
            'Duração do vídeo final' => (string) VideoFigures::duration((int) round($plan->videoSeconds() * 1000)),
            'Tempo estimado' => sprintf('~%s (cenas a renderizar × %s s por segundo de vídeo, mais a montagem)', self::elapsed($plan->estimatedSeconds()), self::factor()),
            'Disco' => sprintf(
                '~%s novos no volume de mídia (cenas intermediárias + vídeo final); o renderer exige ao menos %d GB livres antes de cada render (decisão 86).',
                self::bytes($plan->estimatedDiskBytes()),
                self::minFreeGb(),
            ),
            'Custo' => 'nenhum (o render roda na máquina local)',
        ];

        $html = '<dl style="display: grid; grid-template-columns: max-content 1fr; gap: 0.25rem 1rem">';
        foreach ($rows as $label => $value) {
            $html .= sprintf('<dt style="font-weight: 600">%s</dt><dd>%s</dd>', e($label), e($value));
        }
        $html .= '</dl>';

        if ($plan->lowOnDisk()) {
            $html .= sprintf(
                '<p style="color: rgb(180 83 9); margin-top: 0.75rem">⚠ %s</p>',
                e(sprintf(
                    'Pouco espaço livre no volume de mídia: %s livres, o render vai gravar ~%s e o renderer exige %d GB livres antes de cada render. Libere espaço antes ou o render pode falhar.',
                    self::bytes((int) $plan->freeBytes),
                    self::bytes($plan->estimatedDiskBytes()),
                    self::minFreeGb(),
                )),
            );
        }

        return new HtmlString($html);
    }

    /**
     * The final video: player, duration, size, loudness, warnings (pt_BR by code) and download link; a notice when it
     * is out of date with the current scenes or narration (`$stale`, {@see RenderProduction::finalIsStale()}).
     */
    public static function final(?Asset $final, bool $stale = false): HtmlString|string
    {
        if ($final === null || ! AssetMediaController::serves($final)) {
            return 'Ainda não renderizado: use «Renderizar» quando áudio, imagens, trilha e legendas estiverem prontos.';
        }

        $meta = RenderAssets::meta($final);
        $loudness = is_array($meta['loudness'] ?? null) ? $meta['loudness'] : [];
        $video = is_array($meta['video'] ?? null) ? $meta['video'] : [];
        $url = e(AssetMediaController::url($final));

        $html = $stale
            ? sprintf('<p style="color: rgb(185 28 28); font-weight: 600; margin-bottom: 0.5rem">%s</p>', e(self::STALE))
            : '';
        $html .= sprintf('<video controls preload="metadata" style="width: 100%%; max-width: 48rem; border-radius: 0.5rem" src="%s"></video>', $url);

        $rows = [
            'Duração' => VideoFigures::duration(is_int($meta['duration_ms'] ?? null) ? $meta['duration_ms'] : null) ?? '—',
            'Narração' => is_int($meta['narration_ms'] ?? null) ? sprintf(
                '%s + %s de silêncio no fim%s',
                VideoFigures::duration($meta['narration_ms']),
                number_format((is_int($meta['padded_ms'] ?? null) ? $meta['padded_ms'] : 0) / 1000, 1, ',', '.').' s',
                is_int($meta['trimmed_ms'] ?? null) && $meta['trimmed_ms'] > 0 ? sprintf(' (%d ms cortados)', $meta['trimmed_ms']) : '',
            ) : '—',
            'Quadros' => is_int($meta['frames'] ?? null) ? number_format($meta['frames'], 0, ',', '.') : '—',
            'Tamanho' => is_int($meta['size_bytes'] ?? null) ? self::bytes($meta['size_bytes']) : '—',
            'Loudness' => sprintf(
                'I %s LUFS · TP %s dBTP · LRA %s LU%s',
                self::number($loudness['integrated'] ?? null),
                self::number($loudness['true_peak'] ?? null),
                self::number($loudness['lra'] ?? null),
                is_string($meta['normalization_type'] ?? null) ? ' · normalização '.$meta['normalization_type'] : '',
            ),
            'Vídeo' => $video === [] ? '—' : sprintf(
                '%s %s · %s×%s · %s fps · GOP %s',
                (string) ($video['codec'] ?? '—'),
                (string) ($video['profile'] ?? ''),
                (string) ($video['width'] ?? '—'),
                (string) ($video['height'] ?? '—'),
                (string) ($video['fps'] ?? '—'),
                (string) ($video['gop'] ?? '—'),
            ),
        ];

        $html .= '<dl style="display: grid; grid-template-columns: max-content 1fr; gap: 0.25rem 1rem; margin-top: 0.75rem">';
        foreach ($rows as $label => $value) {
            $html .= sprintf('<dt style="font-weight: 600">%s</dt><dd>%s</dd>', e($label), e($value));
        }
        $html .= '</dl>';

        foreach (self::warnings($meta) as $warning) {
            $html .= sprintf('<p style="color: rgb(180 83 9); margin-top: 0.25rem">⚠ %s</p>', e($warning));
        }

        $html .= sprintf(
            '<p style="margin-top: 0.75rem"><a href="%s" style="text-decoration: underline">Baixar o vídeo (MP4)</a></p>',
            e(AssetMediaController::downloadUrl($final)),
        );

        return new HtmlString($html);
    }

    /**
     * Status of the assembly step (with progress while it runs and the error when it failed).
     */
    public static function assembly(?PipelineStep $step): HtmlString|string
    {
        if ($step === null) {
            return 'Sem render ainda.';
        }

        $html = e(self::status($step));

        if ($step->error !== null && $step->error !== '') {
            $html .= sprintf('<pre style="white-space: pre-wrap; color: rgb(185 28 28); margin-top: 0.5rem; font-size: 0.8rem">%s</pre>', e($step->error));
        }

        return new HtmlString($html);
    }

    /**
     * Table of the scene render steps (script order): status, progress, frames, reuse and error.
     *
     * @param  list<PipelineStep>  $steps
     * @param  list<string>  $order  scene ids in script order
     */
    public static function scenes(Video $video, array $steps, array $order): HtmlString|string
    {
        if ($steps === []) {
            return 'Nenhuma cena renderizada ainda.';
        }

        $position = array_flip($order);
        usort($steps, static fn (PipelineStep $a, PipelineStep $b): int => ($position[(string) $a->scene_key] ?? PHP_INT_MAX) <=> ($position[(string) $b->scene_key] ?? PHP_INT_MAX));

        $assets = Asset::query()
            ->where('video_id', $video->getKey())
            ->where('type', AssetType::Render)
            ->whereNotNull('scene_key')
            ->get()
            ->keyBy('scene_key');

        $html = '<table style="width: 100%; font-size: 0.875rem"><thead><tr>'
            .'<th style="text-align: left">Cena</th><th style="text-align: left">Status</th><th style="text-align: left">Quadros</th>'
            .'<th style="text-align: left">Reaproveitada</th><th style="text-align: left">Erro</th></tr></thead><tbody>';

        foreach ($steps as $step) {
            $asset = $assets->get((string) $step->scene_key);
            $meta = $asset instanceof Asset ? RenderAssets::meta($asset) : [];

            $html .= sprintf(
                '<tr><td style="font-family: monospace">%s</td><td>%s</td><td>%s</td><td>%s</td><td style="color: rgb(185 28 28); white-space: pre-wrap">%s</td></tr>',
                e((string) $step->scene_key),
                e(self::status($step)),
                e(is_int($meta['frames'] ?? null) ? (string) $meta['frames'] : '—'),
                e($asset === null ? '—' : (($meta['reused_from_asset_id'] ?? null) === null ? 'não' : 'sim')),
                e((string) $step->error),
            );
        }

        return new HtmlString($html.'</tbody></table>');
    }

    private static function status(PipelineStep $step): string
    {
        $label = $step->status->label();
        $progress = $step->status === PipelineStepStatus::Running ? RenderSteps::progress($step) : null;

        return $progress === null ? $label : sprintf('%s (%d%%)', $label, (int) round($progress * 100));
    }

    /**
     * The final's warnings as pt_BR text: `{code, message}` by code ({@see RenderErrorMessage::warning()}), plain
     * strings (older finals) as they are.
     *
     * @param  array<string, mixed>  $meta
     * @return list<string>
     */
    public static function warnings(array $meta): array
    {
        $texts = [];

        foreach (is_array($meta['warnings'] ?? null) ? $meta['warnings'] : [] as $warning) {
            if (is_string($warning) && $warning !== '') {
                $texts[] = $warning;
            } elseif (is_array($warning) && is_string($warning['message'] ?? null)) {
                $texts[] = RenderErrorMessage::warning(is_string($warning['code'] ?? null) ? $warning['code'] : null, $warning['message']);
            }
        }

        return $texts;
    }

    public static function bytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1_000_000_000 => number_format($bytes / 1_000_000_000, 2, ',', '.').' GB',
            $bytes >= 1_000_000 => number_format($bytes / 1_000_000, 1, ',', '.').' MB',
            default => number_format($bytes / 1_000, 0, ',', '.').' KB',
        };
    }

    public static function elapsed(int $seconds): string
    {
        return $seconds >= 3_600
            ? sprintf('%d h %02d min', intdiv($seconds, 3_600), intdiv($seconds % 3_600, 60))
            : sprintf('%d min %02d s', intdiv($seconds, 60), $seconds % 60);
    }

    private static function number(mixed $value): string
    {
        return is_int($value) || is_float($value) ? number_format((float) $value, 1, ',', '.') : '—';
    }

    private static function factor(): string
    {
        $factor = config('pipeline.render.seconds_per_video_second');

        return is_int($factor) || is_float($factor) ? number_format((float) $factor, 1, ',', '.') : '2,0';
    }

    private static function minFreeGb(): int
    {
        $gb = config('pipeline.render.min_free_gb');

        return is_int($gb) && $gb >= 0 ? $gb : 10;
    }
}
