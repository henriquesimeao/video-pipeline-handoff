<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Domain\Audio\NarrationAssembler;
use App\Domain\Music\MusicAssets;
use App\Domain\Music\MusicProduction;
use App\Domain\Scripts\ScriptChecksum;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoStatus;
use App\Jobs\Render\AssembleVideo;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * One attempt of a video's assembly step, as run by {@see AssembleVideo} (decisions 68, 75, 92): the scene renders in
 * script order (with their frame counts), `videos/<id>/narration.wav` and the track (when the video has a `music`
 * step) go to `/assemblies`, output `renders/<video_id>/final/<ulid>.mp4`. Never waits: it submits or reads the
 * status once and says when to look again.
 *
 * Before submitting, the scenes are planned again (T14f H1): every scene must have a render whose input hash is the
 * planned one. When an input changed meanwhile (new audio, image, track settings…), the step fails with «A cena …
 * mudou durante o render» and nothing is submitted. When the step's last assembly (kept past a failure) had the same
 * inputs and the service still has it, the step attaches to it instead of queueing another one (T14f M2).
 *
 * Done → `render` asset (`kind` final; meta: the measured frames, duration, size, loudness, normalisation type,
 * `narration_ms`, `padded_ms`, `trimmed_ms`, warnings as `{code, message}`, video info, and what it was built from:
 * `scene_hashes` (scene id → input hash), `narration_sha256`, `hyperframes` — {@see RenderProduction::finalIsStale()}),
 * step `done` and video `review`, in one transaction; the previous final files are removed only then. Failed → step
 * `failed` with the service's error (pt_BR by `error_code`) and the end of its log; the video stays `producing`.
 * Deadlines as for the scenes ({@see RenderSteps::overdue()}).
 */
final readonly class VideoAssemblyRunner
{
    public const string WHAT = 'Montagem do vídeo final';

    public function __construct(
        private Renderer $renderer,
        private RenderAssets $assets,
        private NarrationAssembler $narration,
        private MusicProduction $music,
        private MusicAssets $musicAssets,
        private ScenePlanner $planner,
        private RendererHealthCheck $health,
    ) {}

    /**
     * @param  string|null  $outputName  file name (without extension) of the final video; a new ULID when null
     * @return int|null seconds until the next poll; null when the step is finished (or not this runner's)
     */
    public function run(PipelineStep $step, ?string $outputName = null): ?int
    {
        $step->refresh();

        if ($step->step !== PipelineStepName::Render || $step->scene_key !== null
            || ! in_array($step->status, [PipelineStepStatus::Pending, PipelineStepStatus::Running], true)) {
            return null;
        }

        $video = Video::query()->find($step->video_id);
        if ($video === null) {
            return null;
        }

        if ($step->status === PipelineStepStatus::Pending) {
            $scenes = RenderSteps::sceneSteps($video);

            // Scenes rendered again meanwhile: the last of them queues the assembly again.
            if ($scenes === [] || array_filter($scenes, static fn (PipelineStep $scene): bool => $scene->status !== PipelineStepStatus::Done) !== []) {
                return null;
            }

            RenderSteps::forgetState($step);

            if (! RenderSteps::claim($step)) {
                return null;
            }
        }

        if (RenderSteps::pastHardDeadline($step)) {
            RenderSteps::fail($step, RenderErrorMessage::timedOut(self::WHAT, RenderSteps::maxWaitSeconds()));

            return null;
        }

        try {
            $state = RenderSteps::state($step);

            if ($state === null) {
                [$assembly, $facts] = $this->assembly($video, $step, $outputName);
                $status = $this->attach($step, $facts) ?? $this->submit($step, $assembly, $facts);
                $state = RenderSteps::state($step) ?? [];
            } else {
                try {
                    $status = $this->renderer->assemblyStatus(RenderHandle::assembly((string) $state['id']));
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

            RenderSteps::fail($step, RenderErrorMessage::refused(self::WHAT, $exception));

            return null;
        } catch (RuntimeException $exception) {
            RenderSteps::fail($step, RenderErrorMessage::unexpected(self::WHAT, $exception));

            return null;
        }

        if ($status->isDone()) {
            $this->store($video, $step, $status);

            return null;
        }

        if ($status->isFailed()) {
            RenderSteps::forgetLast($step);
            RenderSteps::fail($step, RenderErrorMessage::failed(self::WHAT, $status->error, $status->logTail, $status->errorCode));

            return null;
        }

        $overdue = RenderSteps::overdue(self::WHAT, $status->isQueued(), $status->startedAt, $state);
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
     * The `/assemblies` request — every scene of the revision (script order) with its current render — and what it is
     * built from (kept in the state and in the final asset's meta).
     *
     * @return array{0: Assembly, 1: array{scene_hashes: array<string, string>, narration_sha256: string, hyperframes: string, fingerprint: string}}
     *
     * @throws ScenePlanException when a scene changed or its render, the narration or the track is missing
     */
    private function assembly(Video $video, PipelineStep $step, ?string $outputName): array
    {
        $version = $this->health->hyperframesVersion();
        if ($version === null) {
            throw ScenePlanException::rendererUnavailable();
        }

        $scenes = [];
        $hashes = [];

        foreach ($this->planner->plan($video, $version) as $planned) {
            $asset = $this->assets->scene($video, $planned->sceneId);

            if ($asset === null || ! RenderAssets::fileExists($asset)) {
                throw new ScenePlanException(sprintf('A cena %s não tem render pronto: use «Renderizar de novo».', $planned->sceneId));
            }

            if ($asset->input_hash !== $planned->inputHash) {
                throw new ScenePlanException(sprintf('A cena %s mudou durante o render: use «Renderizar de novo».', $planned->sceneId));
            }

            $scenes[] = ['path' => $asset->path, 'frames' => $planned->frames()];
            $hashes[$planned->sceneId] = $planned->inputHash;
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
            id: RenderSteps::assemblyId($video, $step->attempts),
            scenes: $scenes,
            narration: $narration->path,
            music: $music,
            output: "renders/{$video->getKey()}/final/{$name}.mp4",
            fps: ScenePlanner::fps(),
        );

        return [$assembly, [
            'scene_hashes' => $hashes,
            'narration_sha256' => $narration->checksum,
            'hyperframes' => $version,
            'fingerprint' => ScriptChecksum::forPayload([
                'scenes' => $scenes,
                'narration' => [$narration->path, $narration->checksum],
                'music' => $music,
                'fps' => $assembly->fps,
            ]),
        ]];
    }

    /**
     * The step's last assembly, when it had the same inputs and the service still has it (queued, running or done).
     *
     * @param  array{fingerprint: string}  $facts
     */
    private function attach(PipelineStep $step, array $facts): ?AssemblyStatus
    {
        $last = RenderSteps::lastSubmitted($step);

        if ($last === null || ($last['fingerprint'] ?? null) !== $facts['fingerprint']) {
            return null;
        }

        try {
            $status = $this->renderer->assemblyStatus(RenderHandle::assembly((string) $last['id']));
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
     * @param  array{scene_hashes: array<string, string>, narration_sha256: string, hyperframes: string, fingerprint: string}  $facts
     */
    private function submit(PipelineStep $step, Assembly $assembly, array $facts): AssemblyStatus
    {
        $handle = $this->renderer->assemble($assembly);
        RenderSteps::putState($step, ['id' => $assembly->id, 'output' => $assembly->output, 'frames' => $assembly->totalFrames(), ...$facts]);

        return $handle->status instanceof AssemblyStatus ? $handle->status : $this->renderer->assemblyStatus($handle);
    }

    private function store(Video $video, PipelineStep $step, AssemblyStatus $status): void
    {
        $state = RenderSteps::state($step) ?? [];
        $output = $status->output ?? (is_string($state['output'] ?? null) ? $state['output'] : null);
        $disk = RenderAssets::disk();

        if ($output === null || ! $disk->exists($output)) {
            RenderSteps::forgetLast($step);
            RenderSteps::fail($step, sprintf('%s: o renderer terminou, mas o arquivo «%s» não está no volume de mídia.', self::WHAT, $output ?? '—'));

            return;
        }

        $meta = [
            'duration_ms' => $status->durationMs,
            'size_bytes' => $status->sizeBytes ?? $disk->size($output),
            'frames' => $status->frames ?? (is_int($state['frames'] ?? null) ? $state['frames'] : null),
            'narration_ms' => $status->narrationMs,
            'padded_ms' => $status->paddedMs,
            'trimmed_ms' => $status->trimmedMs,
            'loudness' => $status->loudness,
            'normalization_type' => $status->normalizationType,
            'warnings' => $status->warnings,
            'video' => $status->video,
            'render_id' => $status->id,
            'scene_hashes' => is_array($state['scene_hashes'] ?? null) ? $state['scene_hashes'] : null,
            'narration_sha256' => is_string($state['narration_sha256'] ?? null) ? $state['narration_sha256'] : null,
            'hyperframes' => is_string($state['hyperframes'] ?? null) ? $state['hyperframes'] : null,
        ];
        $checksum = (string) hash_file('sha256', $disk->path($output));

        $removed = DB::transaction(function () use ($video, $step, $output, $checksum, $meta): array {
            $removed = $this->assets->attachFinal($video, $step, $output, $checksum, $meta);
            $step->forceFill(['status' => PipelineStepStatus::Done, 'error' => null, 'finished_at' => now()])->save();

            $video->refresh();
            if ($video->status === VideoStatus::Producing) {
                $video->forceFill(['status' => VideoStatus::Review])->save();
            }

            return $removed;
        });

        RenderSteps::forgetState($step);
        RenderSteps::forgetLast($step);
        $this->assets->deleteUnreferencedFiles($removed);
    }
}
