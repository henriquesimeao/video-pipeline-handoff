<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Characters\CharacterClips;
use App\Domain\Render\RenderActivity;
use App\Domain\Render\RenderInProgress;
use App\Domain\Render\ScenePlanException;
use App\Domain\Render\ScenePlanner;
use App\Domain\Render\SceneTiming;
use App\Domain\Visuals\Gemini\GeminiException;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Models\Asset;
use App\Models\CharacterClip;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * The `visual` step of a character scene (decision 104), as run by the scene image job
 * ({@see SceneImageGenerator} hands character scenes over here):
 *
 * 1. a bank clip ({@see CharacterClipChooser}) when one matches the scene's codes and covers its slot (the scene's
 *    length from {@see ScenePlanner::sceneTimings()}, so the step waits for every scene's audio: until then it stays
 *    `pending` and `VideoAudioCompleted` queues it). The video gets a `visual` asset pointing to the clip's own file
 *    (no copy, no cost; `meta.kind` `clip`, `clip_id`, codes, duration, frames, fps, size, `slot_ms`, `manual`;
 *    `input_hash` = {@see CharacterClipChooser::clipHash()});
 * 2. otherwise an image drawn by Gemini from the character's approved sheet and set ({@see CharacterPromptBuilder}),
 *    through {@see ImageGeneration} exactly as a scene image (claim, reuse by hash, budget gate and pause, tokens in
 *    the ledger, retries), into a {@see CharacterImageSlot};
 * 3. the Omni clip mode comes later (spike T18c).
 *
 * Manual choices: «Trocar clipe» ({@see chooseClip()}, any clip of the bank) and «Usar imagem» / «Refazer imagem»
 * (the image path) are stored on the asset (`meta.manual`) and survive later runs of the step: the chooser keeps them.
 * A manual clip that left the bank falls back to the automatic choice.
 */
final readonly class CharacterVisuals
{
    public function __construct(
        private ImageGeneration $images,
        private SceneImageAssets $assets,
        private ScenePlanner $planner,
        private RenderActivity $render,
    ) {}

    /**
     * Slot of each scene of the video in ms (real audio), or null while a scene has no audio.
     *
     * @return array<string, int>|null
     */
    public function slots(Video $video): ?array
    {
        try {
            $timings = $this->planner->sceneTimings($video);
        } catch (ScenePlanException) {
            return null;
        }

        return array_map(static fn (SceneTiming $timing): int => ScenePlanner::slotMs($timing), $timings);
    }

    /**
     * Whether the character scenes can be resolved now (every scene has its audio).
     */
    public function audioReady(Video $video): bool
    {
        return $this->slots($video) !== null;
    }

    /**
     * The choice of every character scene of the video. With `$allowEstimate` (the «Produzir» confirmation) the slots
     * are estimated from the narration when the audio is not there yet; otherwise null until it is.
     *
     * @return array<string, CharacterChoice>|null
     */
    public function choices(Video $video, VisualScript $script, bool $allowEstimate = false): ?array
    {
        if ($script->characterScenes === [] || $script->character === null) {
            return [];
        }

        $slots = $video->exists ? $this->slots($video) : null;

        if ($slots === null) {
            if (! $allowEstimate) {
                return null;
            }

            $slots = array_map(static fn (SceneTiming $timing): int => ScenePlanner::slotMs($timing), $this->planner->estimatedSceneTimings($video));
        }

        $clips = $script->character->clips()->orderBy('id')->get()
            ->filter(static fn (CharacterClip $clip): bool => self::fileExists($clip->disk, $clip->path))
            ->values()
            ->all();

        return CharacterClipChooser::choose(
            (string) $script->channel->getKey(),
            $script->characterScenes,
            $slots,
            $clips,
            $video->exists ? $this->manualChoices($video, $script) : [],
        );
    }

    /**
     * Runs a character scene step (the caller checked it is a `visual` step not `done`).
     *
     * @param  bool  $force  «Refazer imagem»: a new image, never reused (also when the redo marker is set)
     * @return int|null seconds to wait when another job holds the step; null when handled or waiting for the audio
     *
     * @throws GeminiException from the image call (the job decides about retries)
     */
    public function generate(PipelineStep $step, bool $force, VisualScript $script, CharacterScene $scene): ?int
    {
        $video = $script->video;
        $stepId = (string) $step->getKey();
        $wantsImage = $force || SceneImageMarkers::hasRedo($stepId) || SceneImageMarkers::hasUseImage($stepId);
        $manualImage = $wantsImage;

        if (! $wantsImage) {
            $choices = $this->choices($video, $script);

            // The slot needs every scene's audio: the step stays `pending`; VideoAudioCompleted queues it again.
            if ($choices === null) {
                return null;
            }

            $choice = $choices[$scene->sceneId];

            if ($choice->isClip()) {
                if (! $this->images->claimStep($step)) {
                    return $this->images->waitForStep($step);
                }

                /** @var CharacterClip $clip */
                $clip = $choice->clip;
                $this->attachClip($video, $step, $scene->sceneId, $clip, $choice->manual, $choice->slotMs, $choice->inputHash);

                return null;
            }

            $manualImage = $choice->manual;
        }

        $wait = $this->images->generate(
            $step,
            $force,
            fn (): ImageTarget => new ImageTarget($script->channel, $scene->prompt, new CharacterImageSlot($this->assets, $scene->sceneId, $manualImage)),
        );

        if ($step->refresh()->status === PipelineStepStatus::Done) {
            SceneImageMarkers::clearUseImage($stepId);
        }

        return $wait;
    }

    /**
     * «Trocar clipe»: the scene uses this clip of the character's bank (any clip, even one that does not match), as a
     * manual choice that survives later runs. No job, no cost: the step is `done` at once.
     *
     * @throws InvalidArgumentException when the step is not a finished character scene step, or the clip is not of the
     *                                  channel's character
     * @throws RenderInProgress while the video's render is under way (nothing changed)
     */
    public function chooseClip(PipelineStep $step, CharacterClip $clip): void
    {
        $step->refresh();
        [$video, $script, $scene] = $this->characterStep($step);

        if (! in_array($step->status, [PipelineStepStatus::Done, PipelineStepStatus::Failed], true) || SceneImageMarkers::isQueued((string) $step->getKey())) {
            throw new InvalidArgumentException('Only a finished character scene step can change its clip.');
        }

        if ($clip->character_id !== $script->character?->getKey() || ! self::fileExists($clip->disk, $clip->path)) {
            throw new InvalidArgumentException('The clip is not in the bank of the channel character.');
        }

        $this->render->assertIdle($video);

        $slot = ($this->slots($video) ?? [])[$scene->sceneId] ?? null;
        $this->attachClip($video, $step, $scene->sceneId, $clip, true, $slot, CharacterClipChooser::clipHash((string) $script->channel->getKey(), $scene->sceneId, $clip));
    }

    /**
     * The video's current asset of the scene and whether it is a bank clip.
     */
    public function current(Video $video, string $sceneId): ?Asset
    {
        return $this->assets->latest($video, $sceneId);
    }

    public static function isClip(?Asset $asset): bool
    {
        return $asset !== null && $asset->type === AssetType::Visual && (SceneImageAssets::meta($asset)['kind'] ?? null) === CharacterChoice::KIND_CLIP;
    }

    /**
     * The manual choices stored on the video's assets: scene id → clip id (manual clip) or null (manual image).
     *
     * @return array<string, string|null>
     */
    private function manualChoices(Video $video, VisualScript $script): array
    {
        $assets = Asset::query()
            ->where('video_id', $video->getKey())
            ->where('type', AssetType::Visual)
            ->whereIn('scene_key', $script->characterSceneIds())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'scene_key', 'meta', 'created_at']);

        $latest = [];
        foreach ($assets as $asset) {
            $latest[(string) $asset->scene_key] ??= $asset;
        }

        $manual = [];
        foreach ($latest as $sceneId => $asset) {
            $meta = SceneImageAssets::meta($asset);

            if (($meta['manual'] ?? false) !== true) {
                continue;
            }

            if (($meta['kind'] ?? null) === CharacterChoice::KIND_CLIP && is_string($meta['clip_id'] ?? null)) {
                $manual[$sceneId] = $meta['clip_id'];
            } elseif (($meta['kind'] ?? null) === CharacterChoice::KIND_IMAGE) {
                $manual[$sceneId] = null;
            }
        }

        return $manual;
    }

    /**
     * Points the video's scene to the clip (replacing its previous asset of the scene) and marks the step `done`, in
     * one transaction. When the video's current asset already is that choice, only the step is marked.
     */
    private function attachClip(Video $video, PipelineStep $step, string $sceneId, CharacterClip $clip, bool $manual, ?int $slotMs, string $inputHash): void
    {
        $current = $this->assets->latest($video, $sceneId);
        $stepId = (string) $step->getKey();

        if ($clip->disk !== SceneImageAssets::DISK) {
            $this->images->fail($step, sprintf('O clipe %s não está no disco local.', $clip->label ?? $clip->getKey()));

            return;
        }

        $removed = DB::transaction(function () use ($video, $step, $sceneId, $clip, $manual, $slotMs, $inputHash, $current): array {
            $sameChoice = $current !== null && $current->input_hash === $inputHash
                && (SceneImageAssets::meta($current)['manual'] ?? false) === $manual;

            $removed = $sameChoice ? [] : $this->assets->attach($video, $step, $sceneId, $inputHash, $clip->path, $clip->sha256, [
                'kind' => CharacterChoice::KIND_CLIP,
                'clip_id' => (string) $clip->getKey(),
                'label' => $clip->label,
                'codes' => $clip->normalisedCodes(),
                'duration_ms' => $clip->duration_ms,
                'frames' => $clip->frames,
                'fps' => $clip->fpsValue(),
                'width' => $clip->width,
                'height' => $clip->height,
                'mime_type' => CharacterClips::TYPES[CharacterClips::extensionOf($clip->path) ?? ''] ?? null,
                'slot_ms' => $slotMs,
                'manual' => $manual,
                'source_type' => CharacterPromptBuilder::SOURCE_TYPE,
                'reused_from_asset_id' => null,
                'cost_ledger_ids' => [],
            ]);

            $step->forceFill([
                'status' => PipelineStepStatus::Done,
                'error' => null,
                'estimated_cost_usd' => '0',
                'finished_at' => now(),
            ])->save();

            return $removed;
        });

        SceneImageMarkers::clearRedo($stepId);
        SceneImageMarkers::clearUseImage($stepId);
        SceneImageMarkers::clearUnreadable($stepId);
        $this->assets->deleteUnreferencedFiles($removed);
    }

    /**
     * @return array{0: Video, 1: VisualScript, 2: CharacterScene}
     *
     * @throws InvalidArgumentException
     */
    private function characterStep(PipelineStep $step): array
    {
        if ($step->step !== PipelineStepName::Visual || $step->scene_key === null) {
            throw new InvalidArgumentException('Not a scene visual step.');
        }

        $video = Video::query()->findOrFail($step->video_id);

        try {
            $script = VisualScript::for($video);
        } catch (VisualScriptException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), previous: $exception);
        }

        $scene = $script->characterScene((string) $step->scene_key);

        if ($scene === null) {
            throw new InvalidArgumentException('Not a character scene step.');
        }

        return [$video, $script, $scene];
    }

    private static function fileExists(string $disk, string $path): bool
    {
        try {
            return Storage::disk($disk)->exists($path);
        } catch (Throwable) {
            return false;
        }
    }
}
