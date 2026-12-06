<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Domain\Animations\Pilot\GeneratedPage;
use App\Domain\Audio\AudioScript;
use App\Domain\Audio\SceneAudioAssets;
use App\Domain\Audio\ScriptScenes;
use App\Domain\Scripts\NarrationDuration;
use App\Domain\Scripts\ScriptChecksum;
use App\Domain\Visuals\SceneImageAssets;
use App\Domain\Visuals\ScenePromptBuilder;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\Renderer as RendererName;
use App\Enums\VideoKind;
use App\Models\Animation;
use App\Models\Asset;
use App\Models\Channel;
use App\Models\PipelineStep;
use App\Models\Video;
use Closure;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The render plan of a video (T14c, decisions 55, 67, 76–78, 89, 90): one {@see PlannedScene} per scene of the
 * revision, in script order. Reads the video's assets and the templates folder, writes nothing.
 *
 * Timing ({@see timeline()}, pure; the PHP port of `sceneTimeline()` in renderer/lib/scene-timing.mjs, checked
 * against it by a golden fixture): the scene offsets come from the audio durations and the pause rule shared with
 * the narration and the captions ({@see ScriptScenes::pauseBeforeMs()}); the cuts sit in the middle of each pause,
 * the video goes on `pipeline.render.tail_ms` after the last word, and the cuts are aligned to whole frames at
 * `pipeline.render.fps`.
 *
 * Cost (T14f M3): the timing of the whole video is computed once per call from one query for every audio duration;
 * {@see planScene()} then builds the variables and the hash of that scene only (one more query for its image), and
 * {@see plan()} reads every image in one query. The template-folder hashes and the logo checksum are computed once per
 * call ({@see ScenePlanContext}).
 *
 * Template and variables per `visual.type`:
 * - `ai_image`, `stock`, `ai_video` → `image_motion`: `image` (the scene's `visual` asset as `media/image.<ext>`) and
 *   `motion`, chosen from the scene id ({@see motion()}: zoom_in, pan_right, zoom_out, pan_left);
 * - `template` → its key, when a HyperFrames folder exists for it: `timeline` gets `year`/`label`; `labeled_diagram`
 *   gets `image` (its illustration, decision 89), `title` and `highlight_label` (humanised `diagram`/`highlight`);
 *   any other key gets its scalar `params` as variables, except the names of the common variables;
 * - `template` with the key `lottie` (decision 107, HyperFrames only) → `animation` (the library animation as
 *   `media/animation.json|lottie`), `animation_frames`, `animation_fps`, `loopable` and `layout` (`full`, or `right`);
 * - `template` with the key `generated_animation` (decision 110) → refused for now: those pages are written only by
 *   `pipeline:animation-pilot` ({@see ScenePlanException::generatedAnimationPilotOnly()});
 * - `character` → with a bank clip (`visual` asset with `meta.kind` `clip`, decision 104) `character_clip` with `clip`
 *   (`media/clip.<ext>`), `clip_frames` and `clip_fps`; with an image drawn from the character's references
 *   `image_motion` (as `ai_image`); without a `visual` asset (no character, a `sprites` one, a hidden one)
 *   `narrator_card` with `channel_name` (decision 78).
 *
 * Common variables (they always win over template-specific ones, T14f L3): `duration_s` (= `frames / fps`),
 * `fade_in_ms`, `fade_out_ms`, the channel colours (`style.colors.primary|background|text`, `#rrggbb`) and fonts
 * (`style.fonts.heading|body`), `fade_color` (= the background), `logo` (`style.logo`: a path on disk `local`, or
 * `{disk, path}`, copied as `media/logo.<ext>`), `section` and `on_screen_text` when the scene has them. An invalid
 * colour or font falls back to the template default.
 *
 * Input hash per scene: sha256 of the canonical JSON of channel id, scene id, template key, the hash of the template
 * folder ({@see HyperFramesTemplates::folderHash()}), variables, media checksums, frames, fps, the scene render
 * settings (`pipeline.render.scene_quality`, `scene_video_bitrate`) and the HyperFrames version the renderer runs
 * (`/health`, cached; T14f L4). Without that version nothing can be planned ({@see ScenePlanException::rendererUnavailable()}).
 * The channel id keeps render reuse inside a channel, as for images and music (decision 84).
 * A `character_clip` scene (both engines) also hashes the service's `clip_fit` (`/health`, T18g): without it that
 * scene cannot be planned ({@see ScenePlanException::clipFitUnavailable()}); other scenes are not affected.
 * A `lottie` scene (HyperFrames only) hashes the animation's sha256 and the `/health` `dotlottie` version the same way
 * ({@see ScenePlanException::dotlottieUnavailable()}).
 *
 * Engines (decision 102): the variables, media and frames are the same for HyperFrames and Remotion; only the hash
 * differs. For HyperFrames it is exactly the T14f hash (its render settings carry the `hyperframes` version, so the
 * scenes rendered before T16 keep their hash). For Remotion it also has `engine: remotion`, its settings are the
 * bitrate, the `remotion` version and the `remotion_bundle` hash (T16c M2), and that version stands for the
 * template-folder hash (the compositions are bundled in the renderer image). A template key Remotion does not implement ({@see RemotionRenderer::TEMPLATES})
 * cannot be planned for it. The engine is the video's (`videos.renderer`) unless the caller asks for the other one
 * (the comparison).
 *
 * Only the long video (landscape, 1920×1080) is planned; Shorts come in Phase 5.
 */
final readonly class ScenePlanner
{
    /** Ken Burns moves of `image_motion`, picked by {@see motion()}. */
    public const array MOTIONS = ['zoom_in', 'pan_right', 'zoom_out', 'pan_left'];

    /** Template defaults (renderer/templates/hyperframes/README.md). */
    public const array DEFAULT_COLORS = ChannelBrand::DEFAULT_COLORS;

    public const string DEFAULT_FONT = ChannelBrand::DEFAULT_FONT;

    public const string IMAGE_TEMPLATE = 'image_motion';

    public const string CHARACTER_TEMPLATE = 'narrator_card';

    /** Template of a character scene that resolved to a bank clip (decision 104; T18b implements it). */
    public const string CLIP_TEMPLATE = 'character_clip';

    /** `meta.kind` of a character scene's clip asset. */
    public const string CLIP_KIND = 'clip';

    /** Layouts of the `lottie` template (decision 107); `params.layout` defaults to the first. */
    public const array LOTTIE_LAYOUTS = ['full', 'right'];

    public const string LOTTIE_DEFAULT_LAYOUT = 'full';

    private const array CLIP_EXTENSIONS = ['mp4', 'mov', 'webm'];

    public const array LOGO_EXTENSIONS = ChannelBrand::LOGO_EXTENSIONS;

    /** Names of the common variables: a template's `params` never set them (T14f L3). */
    public const array COMMON_VARIABLES = [
        'duration_s', 'fade_in_ms', 'fade_out_ms', 'fade_color', 'color_primary', 'color_background', 'color_text',
        'font_heading', 'font_body', 'logo', 'section', 'on_screen_text',
    ];

    public const int DEFAULT_TAIL_MS = 1_000;

    private const array IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    public function __construct(
        private HyperFramesTemplates $templates,
        private SceneImageAssets $images,
        private RendererHealthCheck $health,
    ) {}

    public static function fps(): int
    {
        $fps = config('pipeline.render.fps');

        return is_int($fps) && $fps >= 1 && $fps <= 120 ? $fps : 30;
    }

    /**
     * Silence kept after the last word, in ms (`pipeline.render.tail_ms`).
     */
    public static function tailMs(): int
    {
        return self::configInt('tail_ms', self::DEFAULT_TAIL_MS);
    }

    /**
     * Every scene, in script order.
     *
     * @param  string|null  $engineVersion  version of the engine to hash with; null = the renderer's current one
     * @param  RendererName|null  $engine  null = the video's renderer
     * @return list<PlannedScene>
     *
     * @throws ScenePlanException
     */
    public function plan(Video $video, ?string $engineVersion = null, ?RendererName $engine = null): array
    {
        $context = $this->context($video, $engineVersion, $engine);
        $images = $this->latestPerScene($video, AssetType::Visual, ['id', 'scene_key', 'disk', 'path', 'checksum', 'meta', 'created_at']);
        $find = static fn (string $sceneId): ?Asset => $images[$sceneId] ?? null;

        $planned = [];
        foreach (array_keys($context->scenes) as $index) {
            $planned[] = $this->build($context, $index, $find);
        }

        return $planned;
    }

    /**
     * The scene of the plan with that id, or null; only that scene's variables and hash are built.
     *
     * @throws ScenePlanException
     */
    public function planScene(Video $video, string $sceneId, ?string $engineVersion = null, ?RendererName $engine = null): ?PlannedScene
    {
        $context = $this->context($video, $engineVersion, $engine);

        foreach ($context->scenes as $index => $scene) {
            if ($scene->sceneId === $sceneId) {
                return $this->build($context, $index, fn (string $id): ?Asset => $this->images->latest($video, $id));
            }
        }

        return null;
    }

    /**
     * Input hash of every scene, by scene id (script order).
     *
     * @return array<string, string>
     *
     * @throws ScenePlanException
     */
    public function hashes(Video $video, ?string $engineVersion = null, ?RendererName $engine = null): array
    {
        $hashes = [];
        foreach ($this->plan($video, $engineVersion, $engine) as $scene) {
            $hashes[$scene->sceneId] = $scene->inputHash;
        }

        return $hashes;
    }

    /**
     * Pure timing of the scenes (decision 90, T14e contract, T14f M1) — `sceneTimeline()` of
     * renderer/lib/scene-timing.mjs.
     *
     * Scene i's narration plays at `start_i` (`start_0` = 0; `start_i` = `end_{i−1}` + `pause_i`) for `d_i` ms. The cut
     * between scenes i−1 and i is at `end_{i−1} + pause_i / 2`; the first scene starts at 0 and the last ends `$tailMs`
     * after the end of the narration. Cuts are aligned to frames with `F = round(cut_ms × fps / 1000)` (half up, exact
     * integer math on doubled milliseconds), and scene i has `F_{i+1} − F_i` frames: the total is always
     * `round((narration_ms + tail_ms) × fps / 1000)`. A scene may get 0 frames only when its audio is shorter than a frame.
     *
     * Fades: `fade_in_ms` = half of the pause before (0 for the first scene), `fade_out_ms` = half of the pause after
     * (the tail for the last scene), each at most `$maxFadeMs`.
     *
     * @param  list<int>  $durationsMs  audio duration of each scene
     * @param  list<int>  $pausesBeforeMs  silence before each scene (the first is ignored)
     * @return list<SceneTiming>
     */
    public static function timeline(array $durationsMs, array $pausesBeforeMs, int $fps, int $maxFadeMs = 350, int $tailMs = 0): array
    {
        $count = count($durationsMs);
        $starts = [];
        $position = 0;
        $tailMs = max(0, $tailMs);
        $maxFadeMs = max(0, $maxFadeMs);

        foreach ($durationsMs as $index => $duration) {
            if ($index > 0) {
                $position += max(0, $pausesBeforeMs[$index] ?? 0);
            }

            $starts[] = $position;
            $position += max(0, $duration);
        }

        // Boundaries in doubled milliseconds (a pause midpoint may fall on half a millisecond).
        $boundaries = [0];
        for ($index = 1; $index < $count; $index++) {
            $boundaries[] = 2 * ($starts[$index - 1] + max(0, $durationsMs[$index - 1])) + max(0, $pausesBeforeMs[$index] ?? 0);
        }
        $boundaries[] = 2 * ($position + $tailMs);

        $frames = array_map(static fn (int $doubled): int => intdiv($doubled * $fps + 1000, 2000), $boundaries);
        $half = static fn (int $pause): int => min(intdiv(max(0, $pause), 2), $maxFadeMs);

        $timings = [];
        for ($index = 0; $index < $count; $index++) {
            $timings[] = new SceneTiming(
                index: $index,
                audioStartMs: $starts[$index],
                audioEndMs: $starts[$index] + max(0, $durationsMs[$index]),
                startMs: $boundaries[$index] / 2,
                endMs: $boundaries[$index + 1] / 2,
                startFrame: $frames[$index],
                frames: $frames[$index + 1] - $frames[$index],
                fadeInMs: $index === 0 ? 0 : $half($pausesBeforeMs[$index] ?? 0),
                fadeOutMs: $index === $count - 1 ? min($tailMs, $maxFadeMs) : $half($pausesBeforeMs[$index + 1] ?? 0),
            );
        }

        return $timings;
    }

    /**
     * Ken Burns move of an `image_motion` scene, fixed by its id (same scene, same move, on every render).
     */
    public static function motion(string $sceneId): string
    {
        return self::MOTIONS[hexdec(substr(hash('sha256', $sceneId), 0, 8)) % count(self::MOTIONS)];
    }

    /**
     * Everything shared by the scenes of the video: one query for the audio durations, the timing, the brand.
     *
     * @throws ScenePlanException
     */
    private function context(Video $video, ?string $engineVersion, ?RendererName $engine): ScenePlanContext
    {
        if ($video->short_key !== null || $video->kind === VideoKind::Short) {
            throw ScenePlanException::shortsNotYet();
        }

        $engine ??= $video->renderer;
        $version = $engineVersion ?? $this->health->engineVersion($engine);
        if ($version === null || $version === '') {
            throw ScenePlanException::rendererUnavailable($engine);
        }

        $script = AudioScript::forVideo($video);
        $scenes = $script->scenes->scenes;

        if ($scenes === []) {
            throw ScenePlanException::noScenes();
        }

        [$durations, $pauses] = $this->audioTiming($video, $script);

        $fps = self::fps();
        $payload = $script->revision->getAttribute('payload');

        return new ScenePlanContext(
            video: $video,
            channel: $script->channel,
            scenes: $scenes,
            timeline: self::timeline($durations, $pauses, $fps, self::configInt('max_fade_ms', 350), self::tailMs()),
            raw: self::rawScenes(is_array($payload) ? $payload : []),
            brand: $this->brand($script->channel),
            fps: $fps,
            renderSettings: self::renderSettings($engine, $version),
            templates: $this->templates,
            engine: $engine,
            engineVersion: $version,
        );
    }

    /**
     * The timing of every scene of the video, by scene id ({@see timeline()} with the real audio durations, the pause
     * rule and the tail), without asking the renderer anything. Used for the slot of the character scenes (decision
     * 104).
     *
     * @return array<string, SceneTiming>
     *
     * @throws ScenePlanException when a scene has no audio yet (or the revision has no scenes)
     */
    public function sceneTimings(Video $video): array
    {
        $script = AudioScript::forVideo($video);

        if ($script->scenes->scenes === []) {
            throw ScenePlanException::noScenes();
        }

        [$durations, $pauses] = $this->audioTiming($video, $script);

        return self::keyed($script, self::timeline($durations, $pauses, self::fps(), self::configInt('max_fade_ms', 350), self::tailMs()));
    }

    /**
     * The same timing from durations estimated at 150 words per minute ({@see NarrationDuration}), for the «Produzir»
     * confirmation, before any audio exists.
     *
     * @return array<string, SceneTiming>
     */
    public function estimatedSceneTimings(Video $video): array
    {
        $script = AudioScript::forVideo($video);
        $style = $script->style();
        $durations = [];
        $pauses = [];

        foreach ($script->scenes->scenes as $scene) {
            $durations[] = intdiv(NarrationDuration::words($scene->narration) * 60_000, NarrationDuration::WORDS_PER_MINUTE);
            $pauses[] = $script->scenes->pauseBeforeMs($scene, $style);
        }

        return self::keyed($script, self::timeline($durations, $pauses, self::fps(), self::configInt('max_fade_ms', 350), self::tailMs()));
    }

    /**
     * Length of a scene in the video in ms, from its whole frames (as {@see PlannedScene::durationMs()}).
     */
    public static function slotMs(SceneTiming $timing, ?int $fps = null): int
    {
        $fps ??= self::fps();

        return intdiv($timing->frames * 1000 + intdiv($fps, 2), $fps);
    }

    /**
     * @param  list<SceneTiming>  $timeline
     * @return array<string, SceneTiming>
     */
    private static function keyed(AudioScript $script, array $timeline): array
    {
        $keyed = [];
        foreach ($script->scenes->scenes as $index => $scene) {
            $keyed[$scene->sceneId] ??= $timeline[$index];
        }

        return $keyed;
    }

    /**
     * Audio duration and pause before each scene, in script order, from one query for every audio asset.
     *
     * @return array{0: list<int>, 1: list<int>}
     *
     * @throws ScenePlanException when a scene has no audio yet
     */
    private function audioTiming(Video $video, AudioScript $script): array
    {
        $style = $script->style();
        $audio = $this->latestPerScene($video, AssetType::Audio, ['id', 'scene_key', 'meta', 'created_at']);
        $durations = [];
        $pauses = [];

        foreach ($script->scenes->scenes as $scene) {
            $asset = $audio[$scene->sceneId] ?? null;
            $duration = $asset === null ? null : (SceneAudioAssets::meta($asset)['duration_ms'] ?? null);

            if (! is_int($duration) || $duration <= 0) {
                throw ScenePlanException::missingAudio($scene->sceneId);
            }

            $durations[] = $duration;
            $pauses[] = $script->scenes->pauseBeforeMs($scene, $style);
        }

        return [$durations, $pauses];
    }

    /**
     * Settings of the engine that enter the scene hash, with its version. HyperFrames keeps the T14f shape.
     *
     * @return array<string, string>
     */
    private static function renderSettings(RendererName $engine, string $version): array
    {
        return match ($engine) {
            RendererName::HyperFrames => [
                'quality' => HyperFramesRenderer::sceneQuality(),
                'video_bitrate' => HyperFramesRenderer::sceneVideoBitrate() ?? '',
                'hyperframes' => $version,
            ],
            RendererName::Remotion => [
                'video_bitrate' => RemotionRenderer::sceneVideoBitrate() ?? '',
                ...self::remotionVersion($version),
            ],
        };
    }

    /**
     * `<remotion>+<remotion_bundle>` ({@see RendererHealthCheck::engineVersion()}) split in its two parts; a version
     * without `+` has an empty bundle.
     *
     * @return array{remotion: string, remotion_bundle: string}
     */
    private static function remotionVersion(string $version): array
    {
        $plus = strrpos($version, '+');

        return $plus === false
            ? ['remotion' => $version, 'remotion_bundle' => '']
            : ['remotion' => substr($version, 0, $plus), 'remotion_bundle' => substr($version, $plus + 1)];
    }

    /**
     * One scene of the context.
     *
     * @param  Closure(string): ?Asset  $image  the scene's current image asset
     *
     * @throws ScenePlanException
     */
    private function build(ScenePlanContext $context, int $index, Closure $image): PlannedScene
    {
        $scene = $context->scenes[$index];
        $timing = $context->timeline[$index];
        $raw = $context->raw[$scene->sceneId] ?? [];

        if ($timing->frames < 1) {
            throw ScenePlanException::shortScene($scene->sceneId);
        }

        [$template, $specific, $media] = $this->visual($context, $scene->sceneId, $raw, $image);
        $onScreen = is_string($raw['on_screen_text'] ?? null) ? trim($raw['on_screen_text']) : '';

        $variables = [
            ...$specific,
            'duration_s' => (float) $timing->durationSeconds($context->fps),
            'fade_in_ms' => $timing->fadeInMs,
            'fade_out_ms' => $timing->fadeOutMs,
            ...$context->brand['variables'],
            ...($scene->section !== '' ? ['section' => $scene->section] : []),
            ...($onScreen !== '' ? ['on_screen_text' => $onScreen] : []),
        ];
        $media = [...$media, ...$context->brand['media']];
        ksort($media, SORT_STRING);

        $hashed = [
            'channel_id' => (string) $context->channel->getKey(),
            'scene_id' => $scene->sceneId,
            'template' => $template,
            'template_hash' => $context->folderHash($template),
            'orientation' => HyperFramesTemplates::ORIENTATION,
            'variables' => (object) $variables,
            'media' => (object) array_map(static fn (array $file): string => $file['checksum'], $media),
            'frames' => $timing->frames,
            'fps' => $context->fps,
            'render' => $context->renderSettings,
        ];

        // HyperFrames keeps the T14f hash (its version is in `render.hyperframes`); other engines say which they are.
        if ($context->engine !== RendererName::HyperFrames) {
            $hashed['engine'] = $context->engine->value;
        }

        // How the service fits a clip to its slot (T18g): a change of the fit renders the clip scenes again. Only the
        // `character_clip` scenes carry it, so every other scene hash is as it was.
        if ($template === self::CLIP_TEMPLATE) {
            $hashed['clip_fit'] = $this->health->clipFit() ?? throw ScenePlanException::clipFitUnavailable($scene->sceneId);
        }

        // A `lottie` scene (decision 107) also hashes the animation's content and the version of the dotLottie player
        // the service runs: a replaced animation file or a player upgrade renders those scenes again. Only `lottie`
        // scenes carry them, so every other scene hash is as it was.
        if ($template === Animation::TEMPLATE_KEY) {
            $hashed['animation_sha256'] = $media[(string) $variables['animation']]['checksum'];
            $hashed['dotlottie'] = $this->health->dotlottie() ?? throw ScenePlanException::dotlottieUnavailable($scene->sceneId);
        }

        return new PlannedScene(
            sceneId: $scene->sceneId,
            timing: $timing,
            template: $template,
            variables: $variables,
            media: $media,
            fps: $context->fps,
            inputHash: ScriptChecksum::forPayload($hashed),
            engine: $context->engine,
        );
    }

    /**
     * Template key, template-specific variables and media of one scene.
     *
     * @param  array<array-key, mixed>  $raw  the scene's entry in the payload
     * @param  Closure(string): ?Asset  $image
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, array{disk: string, path: string, checksum: string}>}
     *
     * @throws ScenePlanException
     */
    private function visual(ScenePlanContext $context, string $sceneId, array $raw, Closure $image): array
    {
        $visual = is_array($raw['visual'] ?? null) ? $raw['visual'] : [];
        $type = $visual['type'] ?? null;
        $params = is_array($visual['params'] ?? null) ? $visual['params'] : [];

        if (in_array($type, ScenePromptBuilder::IMAGE_TYPES, true)) {
            $this->assertTemplate($context, self::IMAGE_TEMPLATE);
            [$target, $file] = $this->sceneImage($context->video, $sceneId, $image($sceneId), false);

            return [self::IMAGE_TEMPLATE, ['image' => $target, 'motion' => self::motion($sceneId)], [$target => $file]];
        }

        if ($type === 'character') {
            $asset = $image($sceneId);

            // Decision 104: a character scene with a `visual` step (ready `reference` character) has a bank clip or an
            // image drawn from the references; without one (no character, `sprites`, hidden) it stays a card.
            if ($asset instanceof Asset && (SceneImageAssets::meta($asset)['kind'] ?? null) === self::CLIP_KIND) {
                $this->assertTemplate($context, self::CLIP_TEMPLATE);
                [$target, $file, $clip] = $this->sceneClip($sceneId, $asset);

                return [self::CLIP_TEMPLATE, ['clip' => $target, ...$clip], [$target => $file]];
            }

            if ($asset instanceof Asset) {
                $this->assertTemplate($context, self::IMAGE_TEMPLATE);
                [$target, $file] = $this->sceneImage($context->video, $sceneId, $asset, false);

                return [self::IMAGE_TEMPLATE, ['image' => $target, 'motion' => self::motion($sceneId)], [$target => $file]];
            }

            $this->assertTemplate($context, self::CHARACTER_TEMPLATE);

            return [self::CHARACTER_TEMPLATE, ['channel_name' => (string) $context->channel->name], []];
        }

        $key = $type === 'template' && is_string($visual['template'] ?? null) ? $visual['template'] : (is_string($type) ? $type : '');

        if ($key === Animation::TEMPLATE_KEY) {
            return $this->lottie($context, $sceneId, $params);
        }

        // Decision 110: written by the pilot only until the pipeline step exists (whatever the engine).
        if ($key === GeneratedPage::TEMPLATE_KEY) {
            throw ScenePlanException::generatedAnimationPilotOnly();
        }

        $this->assertTemplate($context, $key);

        if ($key === ScenePromptBuilder::DIAGRAM_TEMPLATE) {
            [$target, $file] = $this->sceneImage($context->video, $sceneId, $image($sceneId), true);

            return [$key, [
                'image' => $target,
                'title' => ScenePromptBuilder::humanise($params['diagram'] ?? null),
                'highlight_label' => ScenePromptBuilder::humanise($params['highlight'] ?? null),
            ], [$target => $file]];
        }

        $variables = [];
        foreach ($params as $name => $value) {
            if (is_string($name) && preg_match(HyperFramesTemplates::KEY_PATTERN, $name) === 1 && ! in_array($name, self::COMMON_VARIABLES, true)
                && (is_string($value) || is_int($value) || is_float($value) || is_bool($value))) {
                $variables[$name] = $value;
            }
        }

        return [$key, $variables, []];
    }

    /**
     * A `lottie` scene (decision 107): the library animation named by `params.animation` as a media file
     * (`media/animation.json` or `media/animation.lottie`, the `animation` variable) with its length, frame rate and
     * loop flag, and the `layout` (`full` unless `params.layout` says `right`). HyperFrames only.
     *
     * @param  array<array-key, mixed>  $params  `visual.params` of the scene
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, array{disk: string, path: string, checksum: string}>}
     *
     * @throws ScenePlanException when the engine is Remotion, the template has no folder, or the animation is gone
     */
    private function lottie(ScenePlanContext $context, string $sceneId, array $params): array
    {
        if ($context->engine === RendererName::Remotion) {
            throw ScenePlanException::lottieOnlyInHyperFrames();
        }

        $this->assertTemplate($context, Animation::TEMPLATE_KEY);

        $name = is_string($params['animation'] ?? null) ? $params['animation'] : '';
        $animation = $name === '' ? null : $context->animation($name);

        if (! $animation instanceof Animation || ! self::exists($animation->disk, $animation->path)) {
            throw ScenePlanException::missingAnimation($sceneId, $name);
        }

        $target = 'media/animation.'.$animation->format->extension();
        $layout = in_array($params['layout'] ?? null, self::LOTTIE_LAYOUTS, true) ? $params['layout'] : self::LOTTIE_DEFAULT_LAYOUT;

        return [
            Animation::TEMPLATE_KEY,
            [
                'animation' => $target,
                'animation_frames' => $animation->frames,
                'animation_fps' => $animation->fpsValue(),
                'loopable' => $animation->loopable,
                'layout' => $layout,
            ],
            [$target => ['disk' => $animation->disk, 'path' => $animation->path, 'checksum' => $animation->sha256]],
        ];
    }

    /**
     * The template must exist for the engine: a HyperFrames folder, or one of the Remotion compositions.
     *
     * @throws ScenePlanException
     */
    private function assertTemplate(ScenePlanContext $context, string $key): void
    {
        $exists = $context->engine === RendererName::Remotion
            ? in_array($key, RemotionRenderer::TEMPLATES, true)
            : $this->templates->has($key);

        if (! $exists) {
            throw ScenePlanException::unknownTemplate($key, $context->engine);
        }
    }

    /**
     * The scene's image asset as a media file of the composition.
     *
     * @return array{0: string, 1: array{disk: string, path: string, checksum: string}}
     *
     * @throws ScenePlanException
     */
    private function sceneImage(Video $video, string $sceneId, ?Asset $asset, bool $diagram): array
    {
        $extension = $asset === null ? '' : strtolower(pathinfo($asset->path, PATHINFO_EXTENSION));

        if (! $asset instanceof Asset || ! in_array($extension, self::IMAGE_EXTENSIONS, true) || ! self::exists($asset->disk, $asset->path)) {
            if ($diagram && $asset === null && ! $this->hasVisualStep($video, $sceneId)) {
                throw ScenePlanException::missingDiagramStep($sceneId);
            }

            throw ScenePlanException::missingVisual($sceneId);
        }

        return ['media/image.'.$extension, ['disk' => $asset->disk, 'path' => $asset->path, 'checksum' => $asset->checksum]];
    }

    /**
     * The scene's bank clip (decision 104) as a media file of the composition, with `clip_frames` and `clip_fps` from
     * the clip's probe (stored on the asset).
     *
     * @return array{0: string, 1: array{disk: string, path: string, checksum: string}, 2: array{clip_frames: int, clip_fps: float}}
     *
     * @throws ScenePlanException
     */
    private function sceneClip(string $sceneId, Asset $asset): array
    {
        $extension = strtolower(pathinfo($asset->path, PATHINFO_EXTENSION));
        $meta = SceneImageAssets::meta($asset);
        $frames = $meta['frames'] ?? null;
        $fps = $meta['fps'] ?? null;

        if (! in_array($extension, self::CLIP_EXTENSIONS, true) || ! is_int($frames) || $frames < 1
            || ! (is_int($fps) || is_float($fps)) || $fps <= 0 || ! self::exists($asset->disk, $asset->path)) {
            throw ScenePlanException::missingVisual($sceneId);
        }

        return [
            'media/clip.'.$extension,
            ['disk' => $asset->disk, 'path' => $asset->path, 'checksum' => $asset->checksum],
            ['clip_frames' => $frames, 'clip_fps' => (float) $fps],
        ];
    }

    private function hasVisualStep(Video $video, string $sceneId): bool
    {
        return PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Visual)
            ->where('scene_key', $sceneId)
            ->exists();
    }

    /**
     * The newest asset of the type per scene of the video, in one query.
     *
     * @param  list<string>  $columns
     * @return array<string, Asset>
     */
    private function latestPerScene(Video $video, AssetType $type, array $columns): array
    {
        $latest = [];

        $assets = Asset::query()
            ->where('video_id', $video->getKey())
            ->where('type', $type)
            ->whereNotNull('scene_key')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get($columns);

        foreach ($assets as $asset) {
            $latest[(string) $asset->scene_key] ??= $asset;
        }

        return $latest;
    }

    /**
     * Channel colours, fonts and logo (common to every scene), see {@see ChannelBrand}.
     *
     * @return array{variables: array<string, string>, media: array<string, array{disk: string, path: string, checksum: string}>}
     *
     * @throws ScenePlanException
     */
    private function brand(Channel $channel): array
    {
        return ChannelBrand::of($channel);
    }

    private static function exists(string $disk, string $path): bool
    {
        try {
            return Storage::disk($disk)->exists($path);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Payload scenes by id (the first entry of a repeated id).
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<string, array<array-key, mixed>>
     */
    private static function rawScenes(array $payload): array
    {
        $byId = [];

        foreach (is_array($payload['scenes'] ?? null) ? $payload['scenes'] : [] as $scene) {
            if (is_array($scene) && is_string($scene['scene_id'] ?? null)) {
                $byId[$scene['scene_id']] ??= $scene;
            }
        }

        return $byId;
    }

    private static function configInt(string $key, int $default): int
    {
        $value = config("pipeline.render.{$key}");

        return is_int($value) && $value >= 0 ? $value : $default;
    }
}
