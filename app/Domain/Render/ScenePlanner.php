<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Domain\Audio\AudioScript;
use App\Domain\Audio\SceneAudioAssets;
use App\Domain\Audio\ScriptScenes;
use App\Domain\Scripts\ScriptChecksum;
use App\Domain\Visuals\SceneImageAssets;
use App\Domain\Visuals\ScenePromptBuilder;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\VideoKind;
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
 * - `character` → `narrator_card` with `channel_name` (decision 78, until Phase 4).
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
 *
 * Only the long video (landscape, 1920×1080) is planned; Shorts come in Phase 5.
 */
final readonly class ScenePlanner
{
    /** Ken Burns moves of `image_motion`, picked by {@see motion()}. */
    public const array MOTIONS = ['zoom_in', 'pan_right', 'zoom_out', 'pan_left'];

    /** Template defaults (renderer/templates/hyperframes/README.md). */
    public const array DEFAULT_COLORS = ['primary' => '#1e40af', 'background' => '#0f172a', 'text' => '#f8fafc'];

    public const string DEFAULT_FONT = 'Inter';

    public const string IMAGE_TEMPLATE = 'image_motion';

    public const string CHARACTER_TEMPLATE = 'narrator_card';

    public const array LOGO_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp', 'svg'];

    /** Names of the common variables: a template's `params` never set them (T14f L3). */
    public const array COMMON_VARIABLES = [
        'duration_s', 'fade_in_ms', 'fade_out_ms', 'fade_color', 'color_primary', 'color_background', 'color_text',
        'font_heading', 'font_body', 'logo', 'section', 'on_screen_text',
    ];

    public const int DEFAULT_TAIL_MS = 1_000;

    private const array IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    private const string COLOR_PATTERN = '/^#[0-9a-f]{6}$/';

    private const string FONT_PATTERN = '/^[A-Za-z0-9 _-]{1,64}$/';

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
     * @param  string|null  $hyperframesVersion  version to hash with; null = the renderer's current one
     * @return list<PlannedScene>
     *
     * @throws ScenePlanException
     */
    public function plan(Video $video, ?string $hyperframesVersion = null): array
    {
        $context = $this->context($video, $hyperframesVersion);
        $images = $this->latestPerScene($video, AssetType::Visual, ['id', 'scene_key', 'disk', 'path', 'checksum', 'created_at']);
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
    public function planScene(Video $video, string $sceneId, ?string $hyperframesVersion = null): ?PlannedScene
    {
        $context = $this->context($video, $hyperframesVersion);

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
    public function hashes(Video $video, ?string $hyperframesVersion = null): array
    {
        $hashes = [];
        foreach ($this->plan($video, $hyperframesVersion) as $scene) {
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
    private function context(Video $video, ?string $hyperframesVersion): ScenePlanContext
    {
        if ($video->short_key !== null || $video->kind === VideoKind::Short) {
            throw ScenePlanException::shortsNotYet();
        }

        $version = $hyperframesVersion ?? $this->health->hyperframesVersion();
        if ($version === null || $version === '') {
            throw ScenePlanException::rendererUnavailable();
        }

        $script = AudioScript::forVideo($video);
        $scenes = $script->scenes->scenes;

        if ($scenes === []) {
            throw ScenePlanException::noScenes();
        }

        $style = $script->style();
        $audio = $this->latestPerScene($video, AssetType::Audio, ['id', 'scene_key', 'meta', 'created_at']);
        $durations = [];
        $pauses = [];

        foreach ($scenes as $scene) {
            $asset = $audio[$scene->sceneId] ?? null;
            $duration = $asset === null ? null : (SceneAudioAssets::meta($asset)['duration_ms'] ?? null);

            if (! is_int($duration) || $duration <= 0) {
                throw ScenePlanException::missingAudio($scene->sceneId);
            }

            $durations[] = $duration;
            $pauses[] = $script->scenes->pauseBeforeMs($scene, $style);
        }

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
            renderSettings: [
                'quality' => HyperFramesRenderer::sceneQuality(),
                'video_bitrate' => HyperFramesRenderer::sceneVideoBitrate() ?? '',
                'hyperframes' => $version,
            ],
            templates: $this->templates,
        );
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

        return new PlannedScene(
            sceneId: $scene->sceneId,
            timing: $timing,
            template: $template,
            variables: $variables,
            media: $media,
            fps: $context->fps,
            inputHash: ScriptChecksum::forPayload([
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
            ]),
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
            $this->assertTemplate(self::IMAGE_TEMPLATE);
            [$target, $file] = $this->sceneImage($context->video, $sceneId, $image($sceneId), false);

            return [self::IMAGE_TEMPLATE, ['image' => $target, 'motion' => self::motion($sceneId)], [$target => $file]];
        }

        if ($type === 'character') {
            $this->assertTemplate(self::CHARACTER_TEMPLATE);

            return [self::CHARACTER_TEMPLATE, ['channel_name' => (string) $context->channel->name], []];
        }

        $key = $type === 'template' && is_string($visual['template'] ?? null) ? $visual['template'] : (is_string($type) ? $type : '');
        $this->assertTemplate($key);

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
     * @throws ScenePlanException
     */
    private function assertTemplate(string $key): void
    {
        if (! $this->templates->has($key)) {
            throw ScenePlanException::unknownTemplate($key);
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
     * Channel colours, fonts and logo (common to every scene).
     *
     * @return array{variables: array<string, string>, media: array<string, array{disk: string, path: string, checksum: string}>}
     *
     * @throws ScenePlanException
     */
    private function brand(Channel $channel): array
    {
        $style = $channel->getAttribute('style');
        $style = is_array($style) ? $style : [];
        $colors = is_array($style['colors'] ?? null) ? $style['colors'] : [];
        $fonts = is_array($style['fonts'] ?? null) ? $style['fonts'] : [];

        $variables = [];
        foreach (self::DEFAULT_COLORS as $name => $default) {
            $value = is_string($colors[$name] ?? null) ? strtolower(trim($colors[$name])) : '';
            $variables['color_'.$name] = preg_match(self::COLOR_PATTERN, $value) === 1 ? $value : $default;
        }
        $variables['fade_color'] = $variables['color_background'];

        foreach (['heading', 'body'] as $name) {
            $value = is_string($fonts[$name] ?? null) ? trim($fonts[$name]) : '';
            $variables['font_'.$name] = preg_match(self::FONT_PATTERN, $value) === 1 ? $value : self::DEFAULT_FONT;
        }

        $media = [];
        $logo = $this->logo($style['logo'] ?? null);
        if ($logo !== null) {
            [$target, $file] = $logo;
            $variables['logo'] = $target;
            $media[$target] = $file;
        }

        return ['variables' => $variables, 'media' => $media];
    }

    /**
     * `style.logo`: null/empty → no logo; a relative path on disk `local`, or `{disk?, path}`.
     *
     * @return array{0: string, 1: array{disk: string, path: string, checksum: string}}|null
     *
     * @throws ScenePlanException
     */
    private function logo(mixed $logo): ?array
    {
        [$disk, $path] = match (true) {
            is_string($logo) => ['local', trim($logo)],
            is_array($logo) => [is_string($logo['disk'] ?? null) && $logo['disk'] !== '' ? $logo['disk'] : 'local', is_string($logo['path'] ?? null) ? trim($logo['path']) : ''],
            default => ['local', ''],
        };

        if ($path === '') {
            return null;
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (str_starts_with($path, '/') || str_contains($path, '\\') || in_array('..', explode('/', $path), true)
            || ! in_array($extension, self::LOGO_EXTENSIONS, true) || config("filesystems.disks.{$disk}") === null) {
            throw ScenePlanException::logo(sprintf('«%s» não é um arquivo de imagem válido (%s) num disco configurado.', $path, implode(', ', self::LOGO_EXTENSIONS)));
        }

        if (! self::exists($disk, $path)) {
            throw ScenePlanException::logo(sprintf('o arquivo «%s» não está no disco «%s».', $path, $disk));
        }

        $stream = Storage::disk($disk)->readStream($path);
        $checksum = null;
        if (is_resource($stream)) {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);
            $checksum = hash_final($context);
            fclose($stream);
        }

        if ($checksum === null) {
            throw ScenePlanException::logo(sprintf('o arquivo «%s» não pôde ser lido.', $path));
        }

        return ['media/logo.'.$extension, ['disk' => $disk, 'path' => $path, 'checksum' => $checksum]];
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
