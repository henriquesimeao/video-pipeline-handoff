<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Domain\Audio\AudioScript;
use App\Domain\Audio\NarrationAssembler;
use App\Domain\Music\MusicAssets;
use App\Domain\Music\MusicProduction;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoStatus;
use App\Jobs\Render\AssembleVideo;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * One attempt of a video's assembly step, as run by {@see AssembleVideo} (decisions 68, 75, 92): the scene renders in
 * script order (with their frame counts), `videos/<id>/narration.wav` and the track (when the video has a `music`
 * step) go to `/assemblies`, output `renders/<video_id>/final/<ulid>.mp4`. Never waits: it submits or reads the
 * status once and says when to look again.
 *
 * Done → `render` asset (`kind` final, with the measured loudness, normalisation type, warnings and video info),
 * step `done` and video `review`, in one transaction; the previous final files are removed only then. Failed → step
 * `failed` with the service's error and the end of its log; the video stays `producing`.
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

        if (RenderSteps::timedOut($step)) {
            RenderSteps::fail($step, RenderErrorMessage::timedOut(self::WHAT, RenderSteps::maxWaitSeconds()));

            return null;
        }

        try {
            $state = RenderSteps::state($step);

            if ($state === null) {
                $assembly = $this->assembly($video, $step, $outputName);
                $handle = $this->renderer->assemble($assembly);
                RenderSteps::putState($step, ['id' => $assembly->id, 'output' => $assembly->output, 'frames' => $assembly->totalFrames()]);
                $status = $handle->status instanceof AssemblyStatus ? $handle->status : $this->renderer->assemblyStatus($handle);
            } else {
                try {
                    $status = $this->renderer->assemblyStatus(RenderHandle::assembly((string) $state['id']));
                } catch (RenderNotFound) {
                    RenderSteps::forgetState($step);

                    return 1;
                }
            }
        } catch (ScenePlanException $exception) {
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
            RenderSteps::fail($step, RenderErrorMessage::failed(self::WHAT, $status->error, $status->logTail));

            return null;
        }

        if ($status->progress !== null) {
            Cache::put(RenderSteps::progressKey($step), $status->progress, RenderSteps::maxWaitSeconds());
        }

        return RenderSteps::pollSeconds();
    }

    /**
     * The `/assemblies` request: every scene of the revision (script order) with its current render.
     *
     * @throws ScenePlanException when a scene render, the narration or the track is missing
     */
    private function assembly(Video $video, PipelineStep $step, ?string $outputName): Assembly
    {
        $scenes = [];

        foreach (AudioScript::forVideo($video)->scenes->scenes as $scene) {
            $asset = $this->assets->scene($video, $scene->sceneId);
            $frames = $asset === null ? null : (RenderAssets::meta($asset)['frames'] ?? null);

            if ($asset === null || ! is_int($frames) || $frames < 1 || ! RenderAssets::fileExists($asset)) {
                throw new ScenePlanException(sprintf('A cena %s não tem render pronto: use «Renderizar de novo».', $scene->sceneId));
            }

            $scenes[] = ['path' => $asset->path, 'frames' => $frames];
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

        return new Assembly(
            id: RenderSteps::assemblyId($video, $step->attempts),
            scenes: $scenes,
            narration: $narration->path,
            music: $music,
            output: "renders/{$video->getKey()}/final/{$name}.mp4",
            fps: ScenePlanner::fps(),
        );
    }

    private function store(Video $video, PipelineStep $step, AssemblyStatus $status): void
    {
        $state = RenderSteps::state($step) ?? [];
        $output = $status->output ?? (is_string($state['output'] ?? null) ? $state['output'] : null);
        $disk = RenderAssets::disk();

        if ($output === null || ! $disk->exists($output)) {
            RenderSteps::fail($step, sprintf('%s: o renderer terminou, mas o arquivo «%s» não está no volume de mídia.', self::WHAT, $output ?? '—'));

            return;
        }

        $meta = [
            'duration_ms' => $status->durationMs,
            'size_bytes' => $status->sizeBytes ?? $disk->size($output),
            'frames' => is_int($state['frames'] ?? null) ? $state['frames'] : null,
            'loudness' => $status->loudness,
            'normalization_type' => $status->normalizationType,
            'warnings' => $status->warnings,
            'video' => $status->video,
            'render_id' => $status->id,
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
        $this->assets->deleteUnreferencedFiles($removed);
    }
}
