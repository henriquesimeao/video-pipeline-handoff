<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Domain\Audio\NarrationAssembler;
use App\Domain\Music\MusicAssets;
use App\Domain\Music\MusicProduction;
use App\Domain\Scripts\ScriptChecksum;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\Renderer as RendererName;
use App\Enums\VideoStatus;
use App\Jobs\Render\AssembleVideo;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * One attempt of a video's assembly step, as run by {@see AssembleVideo} (decisions 68, 75, 92, 102): the scene renders
 * in script order (with their frame counts), `videos/<id>/narration.wav` and the track (when the video has a `music`
 * step) go to `/assemblies`, output `renders/<video_id>/final/<ulid>.mp4`. Never waits: it submits or reads the
 * status once and says when to look again.
 *
 * The step's engine ({@see RenderSteps::engineFor()}) chooses the scene renders: the video's engine for the official
 * `render` assembly, the other one for the `render_compare` assembly (the comparison). Both go through the same
 * `/assemblies` (same mix, loudness and frame rules). The engine is pinned per run as for the scenes (T16c M1).
 *
 * Before submitting, the scenes are planned again (T14f H1): every scene must have a render of that engine whose input
 * hash is the planned one. When an input changed meanwhile (new audio, image, track settings…), the step fails with
 * «A cena … mudou durante o render» and nothing is submitted. When the step's last assembly (kept past a failure) had
 * the same inputs and the service still has it, the step attaches to it instead of queueing another one (T14f M2).
 *
 * Done, official → `render` asset (`kind` final; meta: `engine`, `engine_version` (shown, e.g. `4.0.x+<bundle[0:12]>`
 * for Remotion) and `engine_build` (the full version the scenes were hashed with), the measured frames, duration,
 * size, loudness, normalisation type, `narration_ms`, `padded_ms`, `trimmed_ms`, warnings as `{code, message}`, video
 * info, the timings (T16c M3: `scenes_seconds_wall` = `render_seconds`, first scene step start → last scene step end;
 * `scenes_seconds_sum`, the render time of every scene file used, also of reused ones; `rendered_scenes` and
 * `reused_scenes`; `assembly_seconds`, service start → finish), and what it was built from: `scene_hashes` (scene id →
 * input hash), `narration_sha256`, `hyperframes` for a
 * HyperFrames final — {@see RenderProduction::finalIsStale()}), step `done` and video `review`, in one transaction; the
 * previous final files are removed only then. Done, comparison → the same meta with `kind` comparison
 * ({@see RenderAssets::KIND_COMPARISON}); the video status and the official final are never touched, the previous
 * comparison is replaced. Failed → step `failed` with the service's error (pt_BR by `error_code`) and the end of its
 * log; the video stays as it is. Deadlines as for the scenes ({@see RenderSteps::overdue()}).
 */
final readonly class VideoAssemblyRunner
{
    public const string WHAT = 'Montagem do vídeo final';

    public const string WHAT_COMPARISON = 'Montagem do vídeo de comparação';

    public function __construct(
        private RendererFactory $renderers,
        private RenderAssets $assets,
        private NarrationAssembler $narration,
        private MusicProduction $music,
        private MusicAssets $musicAssets,
        private ScenePlanner $planner,
        private RendererHealthCheck $health,
    ) {}

    public static function what(PipelineStep $step): string
    {
        return $step->step === PipelineStepName::RenderCompare ? self::WHAT_COMPARISON : self::WHAT;
    }

    /**
     * @param  string|null  $outputName  file name (without extension) of the final video; a new ULID when null
     * @return int|null seconds until the next poll; null when the step is finished (or not this runner's)
     */
    public function run(PipelineStep $step, ?string $outputName = null): ?int
    {
        $step->refresh();

        if (! RenderSteps::isRenderStep($step) || $step->scene_key !== null
            || ! in_array($step->status, [PipelineStepStatus::Pending, PipelineStepStatus::Running], true)) {
            return null;
        }

        $video = Video::query()->find($step->video_id);
        if ($video === null) {
            return null;
        }

        if ($step->status === PipelineStepStatus::Pending) {
            $scenes = RenderSteps::sceneSteps($video, $step->step);

            // Scenes rendered again meanwhile: the last of them queues the assembly again.
            if ($scenes === [] || array_filter($scenes, static fn (PipelineStep $scene): bool => $scene->status !== PipelineStepStatus::Done) !== []) {
                return null;
            }

            RenderSteps::forgetState($step);

            if (! RenderSteps::claim($step)) {
                return null;
            }
        }

        $what = self::what($step);
        // Pinned per run (T16c M1), as for the scenes: a state of another engine is dropped.
        $expected = RenderSteps::engineFor($step, $video);
        $state = RenderSteps::stateFor($step, $expected);
        $engine = $state === null ? $expected : RenderSteps::stateEngine($state);
        $renderer = $this->renderers->for($engine);
        RenderSteps::rememberEngine($step, $engine);

        if (RenderSteps::pastHardDeadline($step)) {
            RenderSteps::fail($step, RenderErrorMessage::timedOut($what, RenderSteps::maxWaitSeconds()));

            return null;
        }

        try {
            if ($state === null) {
                [$assembly, $facts] = $this->assembly($video, $step, $engine, $outputName);
                $status = $this->attach($renderer, $step, $facts, $engine) ?? $this->submit($renderer, $step, $assembly, $facts);
                $state = RenderSteps::state($step) ?? [];
            } else {
                try {
                    $status = $renderer->assemblyStatus(RenderHandle::assembly((string) $state['id']));
                } catch (RenderNotFound) {
                    RenderSteps::forgetState($step);
                    RenderSteps::forgetLast($step);

                    return 1;
                }
            }
        } catch (ScenePlanException $exception) {
            if ($exception->retryable) {
                return RenderSteps::ERROR_POLL_SECONDS;
            }

            RenderSteps::fail($step, $exception->getMessage());

            return null;
        } catch (RendererException $exception) {
            if ($exception->isRetryable()) {
                return RenderSteps::ERROR_POLL_SECONDS;
            }

            RenderSteps::fail($step, RenderErrorMessage::refused($what, $exception));

            return null;
        } catch (RuntimeException $exception) {
            RenderSteps::fail($step, RenderErrorMessage::unexpected($what, $exception));

            return null;
        }

        if ($status->isDone()) {
            $this->store($video, $step, $status, $engine);

            return null;
        }

        if ($status->isFailed()) {
            RenderSteps::forgetLast($step);
            RenderSteps::fail($step, RenderErrorMessage::failed($what, $status->error, $status->logTail, $status->errorCode));

            return null;
        }

        $overdue = RenderSteps::overdue($what, $status->isQueued(), $status->startedAt, $state);
        if ($overdue !== null) {
            RenderSteps::fail($step, $overdue);

            return null;
        }

        if ($status->progress !== null) {
            RenderSteps::putProgress($step, $status->progress);
        }

        return RenderSteps::pollSeconds();
    }

    /**
     * The `/assemblies` request — every scene of the revision (script order) with its current render of the engine —
     * and what it is built from (kept in the state and in the final asset's meta).
     *
     * @return array{0: Assembly, 1: array{scene_hashes: array<string, string>, narration_sha256: string, engine: string, engine_version: string, engine_build: string, hyperframes: string|null, rendered_scenes: int, reused_scenes: int, scenes_seconds_sum: float|null, fingerprint: string}}
     *
     * @throws ScenePlanException when a scene changed or its render, the narration or the track is missing
     */
    private function assembly(Video $video, PipelineStep $step, RendererName $engine, ?string $outputName): array
    {
        $version = $this->health->engineVersion($engine);
        if ($version === null) {
            throw ScenePlanException::rendererUnavailable($engine);
        }

        $scenes = [];
        $hashes = [];
        $sceneSteps = [];
        foreach (RenderSteps::sceneSteps($video, $step->step) as $sceneStep) {
            $sceneSteps[(string) $sceneStep->scene_key] ??= $sceneStep;
        }
        $rendered = 0;
        $reused = 0;
        $secondsSum = null;

        foreach ($this->planner->plan($video, $version, $engine) as $planned) {
            $asset = $this->assets->scene($video, $planned->sceneId, $engine);

            if ($asset === null || ! RenderAssets::fileExists($asset)) {
                throw new ScenePlanException(sprintf('A cena %s não tem render pronto: use «Renderizar de novo».', $planned->sceneId));
            }

            if ($asset->input_hash !== $planned->inputHash) {
                throw new ScenePlanException(sprintf('A cena %s mudou durante o render: use «Renderizar de novo».', $planned->sceneId));
            }

            $scenes[] = ['path' => $asset->path, 'frames' => $planned->frames()];
            $hashes[$planned->sceneId] = $planned->inputHash;

            if (self::renderedInThisRun($asset, $sceneSteps[$planned->sceneId] ?? null)) {
                $rendered++;
            } else {
                $reused++;
            }

            $seconds = RenderAssets::meta($asset)['render_seconds'] ?? null;
            if (is_int($seconds) || is_float($seconds)) {
                $secondsSum = ($secondsSum ?? 0.0) + max(0.0, (float) $seconds);
            }
        }

        if ($scenes === []) {
            throw ScenePlanException::noScenes();
        }

        $narration = $this->narration->narration($video);
        if ($narration === null || $narration->disk !== RenderAssets::DISK || ! RenderAssets::disk()->exists($narration->path)) {
            throw new ScenePlanException('A narração completa (narration.wav) não está pronta: confira as etapas de áudio.');
        }

        $music = null;
        if ($this->music->step($video) !== null) {
            $track = $this->musicAssets->current($video);

            if ($track === null || $track->disk !== RenderAssets::DISK || ! RenderAssets::disk()->exists($track->path)) {
                throw new ScenePlanException('A trilha deste vídeo não está pronta: confira a etapa da trilha.');
            }

            $music = $track->path;
        }

        $name = $outputName !== null && preg_match('/^[a-z0-9]{10,40}$/', $outputName) === 1 ? $outputName : Str::lower((string) Str::ulid());
        $assembly = new Assembly(
            id: RenderSteps::assemblyId($video, $step->attempts, $step->step),
            scenes: $scenes,
            narration: $narration->path,
            music: $music,
            output: "renders/{$video->getKey()}/final/{$name}.mp4",
            fps: ScenePlanner::fps(),
        );

        return [$assembly, [
            'scene_hashes' => $hashes,
            'narration_sha256' => $narration->checksum,
            'engine' => $engine->value,
            'engine_version' => (string) RendererHealthCheck::versionLabel($engine, $version),
            'engine_build' => $version,
            'hyperframes' => $engine === RendererName::HyperFrames ? $version : null,
            'rendered_scenes' => $rendered,
            'reused_scenes' => $reused,
            'scenes_seconds_sum' => $secondsSum === null ? null : round($secondsSum, 3),
            'fingerprint' => ScriptChecksum::forPayload([
                'scenes' => $scenes,
                'narration' => [$narration->path, $narration->checksum],
                'music' => $music,
                'fps' => $assembly->fps,
            ]),
        ]];
    }

    /**
     * Whether the scene's render file was made by this run of its step (T16c M3): not reused from another asset, and
     * produced by the step's current attempt. A file the step kept from an earlier run, or one of another step (the
     * comparison's scenes after «Tornar oficial»), counts as reused. Rows written before T16c (no `render_attempt`)
     * count as rendered when the step made them.
     */
    private static function renderedInThisRun(Asset $asset, ?PipelineStep $sceneStep): bool
    {
        $meta = RenderAssets::meta($asset);
        $reusedFrom = $meta['reused_from_asset_id'] ?? null;

        if ((is_string($reusedFrom) && $reusedFrom !== '') || $sceneStep === null || $asset->pipeline_step_id !== $sceneStep->getKey()) {
            return false;
        }

        $attempt = $meta['render_attempt'] ?? null;

        return ! is_int($attempt) || $attempt === $sceneStep->attempts;
    }

    /**
     * The step's last assembly, when it had the same inputs and the service still has it (queued, running or done).
     *
     * @param  array{fingerprint: string}  $facts
     */
    private function attach(Renderer $renderer, PipelineStep $step, array $facts, RendererName $engine): ?AssemblyStatus
    {
        $last = RenderSteps::lastSubmitted($step);

        if ($last === null || ($last['fingerprint'] ?? null) !== $facts['fingerprint'] || RenderSteps::stateEngine($last) !== $engine) {
            return null;
        }

        try {
            $status = $renderer->assemblyStatus(RenderHandle::assembly((string) $last['id']));
        } catch (RenderNotFound) {
            RenderSteps::forgetLast($step);

            return null;
        }

        if ($status->isFailed()) {
            RenderSteps::forgetLast($step);

            return null;
        }

        RenderSteps::putState($step, [...$last, 'submitted_at' => now()->getTimestamp(), 'attached' => true]);

        return $status;
    }

    /**
     * @param  array{scene_hashes: array<string, string>, narration_sha256: string, engine: string, engine_version: string, engine_build: string, hyperframes: string|null, rendered_scenes: int, reused_scenes: int, scenes_seconds_sum: float|null, fingerprint: string}  $facts
     */
    private function submit(Renderer $renderer, PipelineStep $step, Assembly $assembly, array $facts): AssemblyStatus
    {
        $handle = $renderer->assemble($assembly);
        RenderSteps::putState($step, ['id' => $assembly->id, 'output' => $assembly->output, 'frames' => $assembly->totalFrames(), ...$facts]);

        return $handle->status instanceof AssemblyStatus ? $handle->status : $renderer->assemblyStatus($handle);
    }

    private function store(Video $video, PipelineStep $step, AssemblyStatus $status, RendererName $engine): void
    {
        $state = RenderSteps::state($step) ?? [];
        $output = $status->output ?? (is_string($state['output'] ?? null) ? $state['output'] : null);
        $disk = RenderAssets::disk();
        $what = self::what($step);

        if ($output === null || ! $disk->exists($output)) {
            RenderSteps::forgetLast($step);
            RenderSteps::fail($step, sprintf('%s: o renderer terminou, mas o arquivo «%s» não está no volume de mídia.', $what, $output ?? '—'));

            return;
        }

        $comparison = $step->step === PipelineStepName::RenderCompare;
        $int = static fn (string $key): ?int => is_int($state[$key] ?? null) ? $state[$key] : null;
        $sum = $state['scenes_seconds_sum'] ?? null;
        $wall = $this->scenesSeconds($video, $step->step);
        $meta = [
            'engine' => $engine->value,
            'engine_version' => is_string($state['engine_version'] ?? null) ? $state['engine_version'] : null,
            'engine_build' => is_string($state['engine_build'] ?? null) ? $state['engine_build'] : null,
            'duration_ms' => $status->durationMs,
            'size_bytes' => $status->sizeBytes ?? $disk->size($output),
            'frames' => $status->frames ?? $int('frames'),
            'narration_ms' => $status->narrationMs,
            'padded_ms' => $status->paddedMs,
            'trimmed_ms' => $status->trimmedMs,
            'loudness' => $status->loudness,
            'normalization_type' => $status->normalizationType,
            'warnings' => $status->warnings,
            'video' => $status->video,
            'render_id' => $status->id,
            // T16c M3: `scenes_seconds_wall` (= `render_seconds`, kept for older readers) is the wall time of this
            // run; `scenes_seconds_sum` adds the render time of every scene file used, also of the reused ones.
            'render_seconds' => $wall,
            'scenes_seconds_wall' => $wall,
            'scenes_seconds_sum' => is_int($sum) || is_float($sum) ? (float) $sum : null,
            'rendered_scenes' => $int('rendered_scenes'),
            'reused_scenes' => $int('reused_scenes'),
            'assembly_seconds' => self::assemblySeconds($step, $status),
            'scene_hashes' => is_array($state['scene_hashes'] ?? null) ? $state['scene_hashes'] : null,
            'narration_sha256' => is_string($state['narration_sha256'] ?? null) ? $state['narration_sha256'] : null,
            'hyperframes' => is_string($state['hyperframes'] ?? null) ? $state['hyperframes'] : null,
        ];
        $checksum = (string) hash_file('sha256', $disk->path($output));
        $kind = $comparison ? RenderAssets::KIND_COMPARISON : RenderAssets::KIND_FINAL;

        $removed = DB::transaction(function () use ($video, $step, $output, $checksum, $meta, $kind, $comparison): array {
            $removed = $this->assets->attachFinal($video, $step, $output, $checksum, $meta, $kind);
            $step->forceFill(['status' => PipelineStepStatus::Done, 'error' => null, 'finished_at' => now()])->save();

            $video->refresh();
            if (! $comparison && $video->status === VideoStatus::Producing) {
                $video->forceFill(['status' => VideoStatus::Review])->save();
            }

            return $removed;
        });

        RenderSteps::forgetState($step);
        RenderSteps::forgetLast($step);
        $this->assets->deleteUnreferencedFiles($removed);
    }

    /**
     * Wall time of the scene renders of this assembly: the first scene step's start → the last scene step's end
     * (reused scenes take almost nothing).
     */
    private function scenesSeconds(Video $video, PipelineStepName $name): ?float
    {
        $starts = [];
        $ends = [];

        foreach (RenderSteps::sceneSteps($video, $name) as $scene) {
            $startedAt = $scene->getAttribute('started_at');
            $finishedAt = $scene->getAttribute('finished_at');

            if ($startedAt instanceof DateTimeInterface) {
                $starts[] = CarbonImmutable::instance($startedAt);
            }
            if ($finishedAt instanceof DateTimeInterface) {
                $ends[] = CarbonImmutable::instance($finishedAt);
            }
        }

        if ($starts === [] || $ends === []) {
            return null;
        }

        return RenderSteps::secondsBetween(min($starts), max($ends));
    }

    /**
     * How long the service took to assemble: its `started_at` → `finished_at`; without them, the step's start → now.
     */
    private static function assemblySeconds(PipelineStep $step, AssemblyStatus $status): ?float
    {
        if ($status->startedAt !== null) {
            return RenderSteps::secondsBetween($status->startedAt, $status->finishedAt ?? CarbonImmutable::now());
        }

        $startedAt = $step->getAttribute('started_at');

        return RenderSteps::secondsBetween($startedAt instanceof DateTimeInterface ? $startedAt : null, CarbonImmutable::now());
    }
}
