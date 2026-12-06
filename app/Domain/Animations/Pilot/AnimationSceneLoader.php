<?php

declare(strict_types=1);

namespace App\Domain\Animations\Pilot;

use App\Domain\Audio\AudioScript;
use App\Domain\Audio\SceneAudioAssets;
use App\Domain\Captions\InvalidSceneAlignment;
use App\Domain\Captions\SceneAlignmentFile;
use App\Domain\Captions\Word;
use App\Domain\Captions\WordTimings;
use App\Domain\Render\ChannelBrand;
use App\Domain\Render\ScenePlanException;
use App\Domain\Render\ScenePlanner;
use App\Domain\Render\SceneTiming;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoKind;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Reads one scene of a produced video for the pilot ({@see AnimationScene}); writes nothing.
 *
 * The scene must have finished audio (its `audio` step `done` and an `alignment` file): the words and the length come
 * from it. The brief is `--brief` or, for a `generated_animation` scene, its `params.brief` (20–1500 characters); the
 * layout `--layout`, else `params.layout`, else `full`.
 *
 * Timing: the scene's slot in the render plan ({@see ScenePlanner::sceneTimings()}: cut in the middle of each pause,
 * frames aligned, the tail after the last scene). When another scene of the video has no audio yet, the scene is timed
 * on its own (its audio from the first frame, plus the tail) and flagged `standaloneTiming`. Word times are moved from
 * the scene's audio to its composition (`audio start − first frame`).
 *
 * Composition variables are the ones every scene gets (`duration_s`, fades, the channel's colours, fonts, fade colour
 * and logo, `section`, `on_screen_text`), as the render plan builds them.
 */
final readonly class AnimationSceneLoader
{
    public function __construct(
        private ScenePlanner $planner,
        private SceneAudioAssets $audioAssets,
    ) {}

    /**
     * @throws AnimationPilotException
     */
    public function load(Video $video, string $sceneId, ?string $brief = null, ?string $layout = null): AnimationScene
    {
        if ($video->kind === VideoKind::Short || $video->short_key !== null) {
            throw new AnimationPilotException('O piloto só roda em cenas do vídeo longo (1920×1080); Shorts chegam na Fase 5.');
        }

        $script = AudioScript::forVideo($video);
        $scene = $script->scenes->find($sceneId)
            ?? throw new AnimationPilotException(sprintf('A cena %s não existe na revisão deste vídeo.', $sceneId));
        $raw = self::rawScene($script->revision->getAttribute('payload'), $sceneId);
        $visual = is_array($raw['visual'] ?? null) ? $raw['visual'] : [];
        $params = ($visual['template'] ?? null) === GeneratedPage::TEMPLATE_KEY && is_array($visual['params'] ?? null) ? $visual['params'] : [];

        $brief = self::brief($brief, $params, $sceneId);
        $layout = self::layout($layout, $params);
        $alignment = $this->alignment($video, $sceneId);

        [$timing, $standalone] = $this->timing($video, $sceneId, $alignment->durationMs);
        $fps = ScenePlanner::fps();
        $offsetMs = $timing->audioStartMs - $timing->startFrame * 1000 / $fps;

        try {
            $brand = ChannelBrand::of($script->channel);
        } catch (ScenePlanException $exception) {
            throw new AnimationPilotException($exception->getMessage());
        }

        $onScreen = is_string($raw['on_screen_text'] ?? null) ? trim($raw['on_screen_text']) : '';
        $durationSeconds = $timing->durationSeconds($fps);

        return new AnimationScene(
            video: $video,
            channel: $script->channel,
            sceneId: $sceneId,
            brief: $brief,
            layout: $layout,
            narration: $scene->narration,
            section: $scene->section,
            onScreenText: $onScreen,
            title: (string) $script->script->title,
            frames: $timing->frames,
            fps: $fps,
            durationSeconds: $durationSeconds,
            words: array_map(static fn (Word $word): array => [
                'word' => $word->text,
                'start_s' => round(($word->startMs + $offsetMs) / 1000, 3),
                'end_s' => round(($word->endMs + $offsetMs) / 1000, 3),
            ], WordTimings::fromScene($alignment)),
            variables: [
                'duration_s' => (float) $durationSeconds,
                'fade_in_ms' => $timing->fadeInMs,
                'fade_out_ms' => $timing->fadeOutMs,
                ...$brand['variables'],
                ...($scene->section !== '' ? ['section' => $scene->section] : []),
                ...($onScreen !== '' ? ['on_screen_text' => $onScreen] : []),
            ],
            media: $brand['media'],
            standaloneTiming: $standalone,
        );
    }

    /**
     * @param  array<array-key, mixed>  $params
     *
     * @throws AnimationPilotException
     */
    private static function brief(?string $option, array $params, string $sceneId): string
    {
        $brief = $option ?? (is_string($params['brief'] ?? null) ? $params['brief'] : null);

        if ($brief === null) {
            throw new AnimationPilotException(sprintf('A cena %s não é «generated_animation»: informe o brief com --brief="…".', $sceneId));
        }

        $brief = trim($brief);
        $length = mb_strlen($brief);

        if ($length < GeneratedPage::BRIEF_MIN || $length > GeneratedPage::BRIEF_MAX) {
            throw new AnimationPilotException(sprintf('O brief deve ter de %d a %d caracteres (tem %d).', GeneratedPage::BRIEF_MIN, GeneratedPage::BRIEF_MAX, $length));
        }

        return $brief;
    }

    /**
     * @param  array<array-key, mixed>  $params
     *
     * @throws AnimationPilotException
     */
    private static function layout(?string $option, array $params): string
    {
        $layout = $option ?? (is_string($params['layout'] ?? null) ? $params['layout'] : GeneratedPage::DEFAULT_LAYOUT);

        if (! in_array($layout, GeneratedPage::LAYOUTS, true)) {
            throw new AnimationPilotException(sprintf('--layout deve ser %s.', implode(' ou ', GeneratedPage::LAYOUTS)));
        }

        return $layout;
    }

    /**
     * The scene's alignment file, once its audio step is done.
     *
     * @throws AnimationPilotException
     */
    private function alignment(Video $video, string $sceneId): SceneAlignmentFile
    {
        $done = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Audio)
            ->where('scene_key', $sceneId)
            ->where('status', PipelineStepStatus::Done)
            ->exists();
        $asset = $done ? $this->audioAssets->latest($video, $sceneId, AssetType::Alignment) : null;

        $notReady = new AnimationPilotException(sprintf('A cena %s ainda não tem o áudio pronto (etapa de áudio concluída e alinhamento das palavras): produza o áudio antes do piloto.', $sceneId));

        if ($asset === null) {
            throw $notReady;
        }

        try {
            $json = Storage::disk($asset->disk)->get($asset->path);
            $file = is_string($json) ? SceneAlignmentFile::fromJson($json) : throw $notReady;
        } catch (InvalidSceneAlignment $exception) {
            throw new AnimationPilotException(sprintf('O alinhamento da cena %s não pôde ser lido: %s', $sceneId, $exception->getMessage()));
        } catch (AnimationPilotException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw $notReady;
        }

        return $file;
    }

    /**
     * @return array{0: SceneTiming, 1: bool} the timing and whether it was computed for the scene alone
     */
    private function timing(Video $video, string $sceneId, int $durationMs): array
    {
        try {
            $timing = $this->planner->sceneTimings($video)[$sceneId] ?? null;
        } catch (ScenePlanException) {
            $timing = null;
        }

        if ($timing !== null) {
            return [$timing, false];
        }

        $maxFade = config('pipeline.render.max_fade_ms');

        return [ScenePlanner::timeline([max(1, $durationMs)], [0], ScenePlanner::fps(), is_int($maxFade) ? $maxFade : 350, ScenePlanner::tailMs())[0], true];
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function rawScene(mixed $payload, string $sceneId): array
    {
        foreach (is_array($payload) && is_array($payload['scenes'] ?? null) ? $payload['scenes'] : [] as $scene) {
            if (is_array($scene) && ($scene['scene_id'] ?? null) === $sceneId) {
                return $scene;
            }
        }

        return [];
    }
}
