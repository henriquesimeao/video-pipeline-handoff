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
use App\Enums\Renderer;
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

    /** Sample instants of the comparison, in % of the duration. */
    public const array SAMPLE_PERCENTS = [10, 35, 60, 85];

    /**
     * Alpine component of the comparison players: «Quadros de amostra» seek both (paused), and while `synced`, play,
     * pause and seek of one drive the other (a seek is mirrored only when they differ by more than 0.1 s, so the two
     * never bounce).
     */
    private const string SYNC_COMPONENT = '{ synced: false,'
        .' players() { return [this.$refs.official, this.$refs.comparison]; },'
        .' other(video) { return video === this.$refs.official ? this.$refs.comparison : this.$refs.official; },'
        .' seek(seconds) { for (const video of this.players()) { video.pause(); video.currentTime = seconds; } },'
        .' onPlay(event) { if (! this.synced) return; const other = this.other(event.target); if (other.paused) { other.currentTime = event.target.currentTime; other.play(); } },'
        .' onPause(event) { if (! this.synced) return; const other = this.other(event.target); if (! other.paused) other.pause(); },'
        .' onSeeked(event) { if (! this.synced) return; const other = this.other(event.target); if (Math.abs(other.currentTime - event.target.currentTime) > 0.1) other.currentTime = event.target.currentTime; } }';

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
            'Renderizador' => self::engineLabel($meta),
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
     * Status of the assembly step (with progress while it runs, the engine it last ran with, and the error when it
     * failed).
     */
    public static function assembly(?PipelineStep $step): HtmlString|string
    {
        if ($step === null) {
            return 'Sem render ainda.';
        }

        $engine = RenderSteps::lastEngine($step);
        $html = e(self::status($step).($engine === null ? '' : ' · '.$engine->label()));

        if ($step->error !== null && $step->error !== '') {
            $html .= sprintf('<pre style="white-space: pre-wrap; color: rgb(185 28 28); margin-top: 0.5rem; font-size: 0.8rem">%s</pre>', e($step->error));
        }

        return new HtmlString($html);
    }

    /**
     * Table of the scene render steps (script order): status, progress, the engine the step last ran with
     * ({@see RenderSteps::lastEngine()}), frames, reuse and error.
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
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $html = '<table style="width: 100%; font-size: 0.875rem"><thead><tr>'
            .'<th style="text-align: left">Cena</th><th style="text-align: left">Status</th><th style="text-align: left">Motor</th>'
            .'<th style="text-align: left">Quadros</th><th style="text-align: left">Reaproveitada</th><th style="text-align: left">Erro</th></tr></thead><tbody>';

        foreach ($steps as $step) {
            $produced = $assets->first(fn (Asset $asset): bool => $asset->pipeline_step_id === $step->getKey());
            $engine = RenderSteps::rememberedEngine($step) ?? ($produced instanceof Asset ? RenderAssets::engine($produced) : null);
            $asset = $assets->first(fn (Asset $asset): bool => $asset->scene_key === $step->scene_key
                && RenderAssets::engine($asset) === ($engine ?? $video->renderer));
            $meta = $asset instanceof Asset ? RenderAssets::meta($asset) : [];

            $html .= sprintf(
                '<tr><td style="font-family: monospace">%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td style="color: rgb(185 28 28); white-space: pre-wrap">%s</td></tr>',
                e((string) $step->scene_key),
                e(self::status($step)),
                e($engine?->label() ?? '—'),
                e(is_int($meta['frames'] ?? null) ? (string) $meta['frames'] : '—'),
                e($asset === null ? '—' : (($meta['reused_from_asset_id'] ?? null) === null ? 'não' : 'sim')),
                e((string) $step->error),
            );
        }

        return new HtmlString($html.'</tbody></table>');
    }

    /**
     * «Comparação de renderizadores» (decision 102): the official final (left) and the comparison final side by side,
     * a table of their figures (engine, render time of the scenes and of the assembly, total, size, bitrate, duration,
     * loudness, warnings) and «Quadros de amostra»: buttons that seek both players to 10 %, 35 %, 60 % and 85 % of the
     * duration, and «Sincronizar», which makes play, pause and seek of one player drive the other. The players are
     * driven by a small Alpine component on the page (no server-side frame extraction); the wrapper is `wire:ignore`,
     * so a Livewire re-render never resets the players while they play (T16c L5). A comparison out of date with the
     * current inputs (`$stale`, {@see RenderProduction::comparisonIsStale()}) is flagged above the players.
     */
    public static function comparison(Asset $official, Asset $comparison, bool $stale = false): HtmlString
    {
        $officialMeta = RenderAssets::meta($official);
        $comparisonMeta = RenderAssets::meta($comparison);

        $player = static fn (Asset $asset, string $ref, string $caption): string => sprintf(
            '<figure style="margin: 0"><figcaption style="font-weight: 600; margin-bottom: 0.25rem">%s</figcaption>'
            .'<video x-ref="%s" controls preload="metadata" style="width: 100%%; border-radius: 0.5rem" src="%s"'
            .' x-on:play="onPlay($event)" x-on:pause="onPause($event)" x-on:seeked="onSeeked($event)"></video></figure>',
            e($caption),
            $ref,
            e(AssetMediaController::url($asset)),
        );

        $html = $stale
            ? sprintf('<p style="color: rgb(185 28 28); font-weight: 600; margin-bottom: 0.5rem">%s</p>', e(RenderProduction::STALE_COMPARISON))
            : '';
        $html .= sprintf('<div wire:ignore x-data="%s">', e(self::SYNC_COMPONENT));
        $html .= '<div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem">';
        $html .= $player($official, 'official', 'Oficial — '.self::engineLabel($officialMeta));
        $html .= $player($comparison, 'comparison', 'Comparação — '.self::engineLabel($comparisonMeta));
        $html .= '</div>';

        $html .= '<div style="display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; margin-top: 0.75rem">'
            .'<span style="font-weight: 600">Quadros de amostra:</span>';
        foreach (self::sampleInstants($officialMeta, $comparisonMeta) as $percent => $seconds) {
            $html .= sprintf(
                '<button type="button" x-on:click="seek(%s)" style="padding: 0.125rem 0.5rem; border: 1px solid rgb(209 213 219); border-radius: 0.375rem">%s</button>',
                e(number_format($seconds, 3, '.', '')),
                e(sprintf('%d %% (%s)', $percent, VideoFigures::duration((int) round($seconds * 1000)))),
            );
        }
        $html .= '<button type="button" x-on:click="synced = ! synced" x-text="synced ? \'Sincronizado (clique para soltar)\' : \'Sincronizar\'"'
            .' style="padding: 0.125rem 0.5rem; border: 1px solid rgb(209 213 219); border-radius: 0.375rem; font-weight: 600">Sincronizar</button>';
        $html .= '</div>';

        $rows = self::comparisonRows($officialMeta, $comparisonMeta);
        $html .= '<table style="width: 100%; font-size: 0.875rem; margin-top: 0.75rem"><thead><tr>'
            .'<th style="text-align: left"></th><th style="text-align: left">Oficial</th><th style="text-align: left">Comparação</th></tr></thead><tbody>';
        foreach ($rows as $label => [$left, $right]) {
            $html .= sprintf('<tr><td style="font-weight: 600">%s</td><td>%s</td><td>%s</td></tr>', e($label), e($left), e($right));
        }
        $html .= '</tbody></table>';

        return new HtmlString($html.'</div>');
    }

    /**
     * Seconds of the sample instants (10 %, 35 %, 60 %, 85 % of the duration), by percent.
     *
     * @param  array<string, mixed>  $official
     * @param  array<string, mixed>  $comparison
     * @return array<int, float>
     */
    public static function sampleInstants(array $official, array $comparison): array
    {
        $durationMs = is_int($official['duration_ms'] ?? null) ? $official['duration_ms'] : (is_int($comparison['duration_ms'] ?? null) ? $comparison['duration_ms'] : 0);
        $instants = [];

        foreach (self::SAMPLE_PERCENTS as $percent) {
            $instants[$percent] = round($durationMs * $percent / 100_000, 3);
        }

        return $instants;
    }

    /**
     * @param  array<string, mixed>  $official
     * @param  array<string, mixed>  $comparison
     * @return array<string, array{0: string, 1: string}>
     */
    private static function comparisonRows(array $official, array $comparison): array
    {
        $figure = static function (array $meta): array {
            $loudness = is_array($meta['loudness'] ?? null) ? $meta['loudness'] : [];
            $wall = self::seconds($meta['scenes_seconds_wall'] ?? $meta['render_seconds'] ?? null);
            $sum = self::seconds($meta['scenes_seconds_sum'] ?? null);
            $assembly = self::seconds($meta['assembly_seconds'] ?? null);
            $rendered = is_int($meta['rendered_scenes'] ?? null) ? $meta['rendered_scenes'] : null;
            $reused = is_int($meta['reused_scenes'] ?? null) ? $meta['reused_scenes'] : null;
            // Every scene came from earlier renders: the wall time says nothing about the engine.
            $allReused = $rendered === 0 && $reused !== null && $reused > 0 ? ' (reaproveitado)' : '';
            $warnings = self::warnings($meta);

            return [
                'Renderizador' => self::engineLabel($meta),
                'Cenas renderizadas / reaproveitadas' => $rendered === null || $reused === null ? '—' : sprintf('%d / %d', $rendered, $reused),
                'Tempo das cenas (relógio)' => $wall === null ? '—' : self::elapsed((int) round($wall)).$allReused,
                'Tempo das cenas (soma por cena)' => $sum === null ? '—' : self::elapsed((int) round($sum)),
                'Tempo da montagem' => $assembly === null ? '—' : self::elapsed((int) round($assembly)),
                'Tempo total' => $wall === null || $assembly === null ? '—' : self::elapsed((int) round($wall + $assembly)).$allReused,
                'Tamanho' => is_int($meta['size_bytes'] ?? null) ? self::bytes($meta['size_bytes']) : '—',
                'Taxa média' => self::bitrate($meta),
                'Duração' => VideoFigures::duration(is_int($meta['duration_ms'] ?? null) ? $meta['duration_ms'] : null) ?? '—',
                'Loudness' => sprintf(
                    'I %s LUFS · TP %s dBTP · LRA %s LU',
                    self::number($loudness['integrated'] ?? null),
                    self::number($loudness['true_peak'] ?? null),
                    self::number($loudness['lra'] ?? null),
                ),
                'Avisos' => $warnings === [] ? 'nenhum' : implode(' · ', $warnings),
            ];
        };

        $left = $figure($official);
        $right = $figure($comparison);
        $rows = [];

        foreach ($left as $label => $value) {
            $rows[$label] = [$value, $right[$label]];
        }

        return $rows;
    }

    /**
     * Engine of a render's meta, with its version when known (e.g. «HyperFrames 0.10.15»).
     *
     * @param  array<string, mixed>  $meta
     */
    public static function engineLabel(array $meta): string
    {
        $engine = Renderer::tryFrom(is_string($meta['engine'] ?? null) ? $meta['engine'] : '') ?? Renderer::HyperFrames;
        $version = $meta['engine_version'] ?? ($engine === Renderer::HyperFrames ? ($meta['hyperframes'] ?? null) : null);

        return $engine->label().(is_string($version) && $version !== '' ? ' '.$version : '');
    }

    /**
     * Average bitrate of a final (size × 8 ÷ duration), in Mbit/s.
     *
     * @param  array<string, mixed>  $meta
     */
    private static function bitrate(array $meta): string
    {
        $size = $meta['size_bytes'] ?? null;
        $duration = $meta['duration_ms'] ?? null;

        if (! is_int($size) || ! is_int($duration) || $duration <= 0) {
            return '—';
        }

        return number_format($size * 8 / ($duration / 1000) / 1_000_000, 1, ',', '.').' Mbit/s';
    }

    private static function seconds(mixed $value): ?float
    {
        return is_int($value) || is_float($value) ? (float) $value : null;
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
