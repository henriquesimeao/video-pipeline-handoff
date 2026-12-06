<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Characters\CharacterClips;
use App\Domain\Costs\CostMath;
use App\Domain\Render\RenderActivity;
use App\Domain\Render\RenderInProgress;
use App\Domain\Render\ScenePlanException;
use App\Domain\Render\ScenePlanner;
use App\Domain\Render\SceneTiming;
use App\Domain\Visuals\Gemini\GeminiException;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Exceptions\MissingPriceException;
use App\Models\Asset;
use App\Models\CharacterClip;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * The `visual` step of a character scene (decision 104), as run by the scene image job ({@see SceneImageGenerator}
 * hands character scenes over here):
 *
 * 1. a bank clip ({@see CharacterClipChooser}) when one matches the scene's codes and covers its slot (the scene's
 *    length from {@see ScenePlanner::sceneTimings()}, so the step waits for every scene's audio: until then it stays
 *    `pending` and `VideoAudioCompleted` queues it). The video gets a `visual` asset pointing to the clip's own file
 *    (no copy, no cost; `meta.kind` `clip`, `clip_id`, codes, duration, frames, fps, size, `slot_ms`, `manual`,
 *    `fallback`; `input_hash` = {@see CharacterClipChooser::clipHash()});
 * 2. otherwise an image drawn by Gemini from the character's approved sheet and set ({@see CharacterPromptBuilder}),
 *    through {@see ImageGeneration} exactly as a scene image (claim, reuse by hash, budget gate and pause, tokens in
 *    the ledger, retries), into a {@see CharacterImageSlot};
 * 3. the Omni clip mode comes later (spike T18c).
 *
 * Manual choices: «Trocar clipe» ({@see chooseClip()}, any clip of the bank) and «Usar imagem» (the image path) are
 * stored on the asset (`meta.manual`) and survive later runs of the step: the chooser keeps them. «Refazer imagem» keeps
 * the mode the image already had (an automatic image stays automatic), and «Voltar à escolha automática»
 * ({@see automatic()}) clears the manual flag. A manual clip that left the bank falls back to the automatic choice.
 *
 * The audio of a video can be made again after the step is done: on `VideoAudioCompleted`, {@see reconcile()} resets the
 * finished automatic steps whose clip no longer fits the new slot (a manual clip stays, with a warning on the page,
 * {@see manualClipWarning()}).
 *
 * A character scene whose channel character is no longer ready (deleted, sheet or set un-approved, character changed)
 * never falls into the plain image path: {@see unavailable()} ends its step `done` without an asset, and the render
 * uses the narrator card.
 */
final readonly class CharacterVisuals
{
    /** `error` note of a character scene step that resolved to the narrator card because the character is gone. */
    public const string UNAVAILABLE_NOTE = 'Personagem do canal indisponível: a cena usa o cartão do narrador.';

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
     * @param  list<string>  $ignoreManual  scene ids whose manual choice is ignored (the estimate of «Voltar à escolha
     *                                      automática»)
     * @return array<string, CharacterChoice>|null
     */
    public function choices(Video $video, VisualScript $script, bool $allowEstimate = false, array $ignoreManual = []): ?array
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

        [$manual, $fixed] = $video->exists ? $this->stored($video, $script, $ignoreManual) : [[], []];

        return CharacterClipChooser::choose((string) $script->channel->getKey(), $script->characterScenes, $slots, $clips, $manual, $fixed, $video->kind);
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
        $forced = $force || SceneImageMarkers::hasRedo($stepId);
        $useImage = SceneImageMarkers::hasUseImage($stepId);
        $wantsImage = $forced || $useImage;
        // Only «Usar imagem» makes an image manual; «Refazer imagem» keeps the mode the image already had.
        $manualImage = $useImage || ($forced && self::isManualImage($this->assets->latest($video, $scene->sceneId)));

        if (! $wantsImage) {
            $claimed = false;
            $choice = null;

            for ($attempt = 0; $attempt < 2; $attempt++) {
                $choices = $this->choices($video, $script);

                // The slot needs every scene's audio: the step stays `pending`; VideoAudioCompleted queues it again.
                if ($choices === null) {
                    if ($claimed) {
                        $this->releaseClaim($step);
                    }

                    return null;
                }

                $choice = $choices[$scene->sceneId];

                if (! $choice->isClip()) {
                    break;
                }

                if (! $claimed) {
                    if (! $this->images->claimStep($step)) {
                        return $this->images->waitForStep($step);
                    }

                    $claimed = true;
                }

                if ($this->attachClip($video, $step, $choice)) {
                    return null;
                }

                // The clip left the bank between the choice and the attach: choose again (once).
                $choice = null;
            }

            if ($choice === null) {
                $this->images->fail($step, 'O clipe escolhido saiu do banco do personagem enquanto a cena era montada; use «Tentar de novo».');

                return null;
            }

            if ($claimed) {
                $this->releaseClaim($step);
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
     * A character scene whose channel character is no longer ready (T18f M1): the step ends `done` without an asset
     * (the video's old asset of the scene is removed) and with {@see UNAVAILABLE_NOTE}; the render uses the narrator
     * card, so it is not blocked.
     *
     * @return int|null seconds to wait when another job holds the step
     */
    public function unavailable(PipelineStep $step, Video $video): ?int
    {
        if (! $this->images->claimStep($step)) {
            return $this->images->waitForStep($step);
        }

        $stepId = (string) $step->getKey();

        $removed = DB::transaction(function () use ($video, $step): array {
            $removed = $this->assets->detach($video, (string) $step->scene_key);

            $step->forceFill([
                'status' => PipelineStepStatus::Done,
                'error' => self::UNAVAILABLE_NOTE,
                'estimated_cost_usd' => '0',
                'finished_at' => now(),
            ])->save();

            return $removed;
        });

        SceneImageMarkers::clearRedo($stepId);
        SceneImageMarkers::clearUseImage($stepId);
        SceneImageMarkers::clearUnreadable($stepId);
        $this->assets->deleteUnreferencedFiles($removed);

        return null;
    }

    /**
     * «Trocar clipe»: the scene uses this clip of the character's bank (any clip, even one that does not match), as a
     * manual choice that survives later runs. No job, no cost: the step is `done` at once.
     *
     * @throws InvalidArgumentException when the step is not a finished character scene step (or one is queued for it),
     *                                  the clip is not of the channel's character, or it left the bank meanwhile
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
        $choice = new CharacterChoice($scene->sceneId, CharacterChoice::KIND_CLIP, $clip, true, $slot, CharacterClipChooser::clipHash((string) $script->channel->getKey(), $scene->sceneId, $clip));

        if (! $this->attachClip($video, $step, $choice)) {
            throw new InvalidArgumentException('The clip left the bank of the channel character.');
        }
    }

    /**
     * «Voltar à escolha automática»: clears the manual flag of the scene's asset and resets the step to `pending` with
     * a fresh estimate; the next run chooses like the first one (a matching bank clip, else the image). The caller
     * queues it ({@see VisualProduction::returnToAutomatic()}).
     *
     * @throws InvalidArgumentException when the step is not a finished character scene step, or one is queued for it
     * @throws RenderInProgress while the video's render is under way (nothing changed)
     */
    public function automatic(PipelineStep $step): void
    {
        $step->refresh();
        [$video, $script, $scene] = $this->characterStep($step);
        $stepId = (string) $step->getKey();

        if (! in_array($step->status, [PipelineStepStatus::Done, PipelineStepStatus::Failed], true) || SceneImageMarkers::isQueued($stepId)) {
            throw new InvalidArgumentException('Only a finished character scene step can return to the automatic choice.');
        }

        $this->render->assertIdle($video);

        $asset = $this->assets->latest($video, $scene->sceneId);
        if ($asset !== null && (SceneImageAssets::meta($asset)['manual'] ?? false) === true) {
            $asset->forceFill(['meta' => [...SceneImageAssets::meta($asset), 'manual' => false]])->save();
        }

        SceneImageMarkers::clearUseImage($stepId);
        SceneImageMarkers::clearRedo($stepId);
        SceneImageMarkers::clearUnreadable($stepId);

        $step->forceFill([
            'status' => PipelineStepStatus::Pending,
            'error' => null,
            'finished_at' => null,
            'estimated_cost_usd' => $this->estimateOf($video, $script, $scene),
        ])->save();
    }

    /**
     * What «Voltar à escolha automática» would cost: `0.0000` for a bank clip or a reusable image, else the image
     * estimate; null without a usable price (or when the step is not a character scene step).
     */
    public function automaticEstimate(PipelineStep $step): ?string
    {
        try {
            [$video, $script, $scene] = $this->characterStep($step);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $this->estimateOf($video, $script, $scene, [$scene->sceneId]);
    }

    /**
     * After the audio of the video was (re)made: the finished steps of its character scenes are checked against the
     * real slots (T18f M2). Only the automatic ones move, and never to spend money by a mere refresh:
     * - a bank clip that no longer passes {@see CharacterClipChooser::matches()} (the slot grew, or the clip changed) →
     *   `pending` again, to choose again (maybe another clip, else the image);
     * - an automatic image whose new choice is a clip → `pending` again (free);
     * - an automatic image stays an image; a clip that still fits stays, with its `slot_ms` refreshed; a manual choice
     *   always stays (its `slot_ms` too: {@see manualClipWarning()}).
     * Nothing moves while the video's render is under way.
     *
     * @return list<string> ids of the steps reset to `pending` (the caller queues them)
     */
    public function reconcile(Video $video): array
    {
        try {
            $script = VisualScript::for($video);
        } catch (VisualScriptException) {
            return [];
        }

        $slots = $this->slots($video);

        if ($script->characterScenes === [] || $script->character === null || $slots === null || $this->render->isInProgress($video)) {
            return [];
        }

        $choices = $this->choices($video, $script);

        if ($choices === null) {
            return [];
        }

        $done = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Visual)
            ->where('status', PipelineStepStatus::Done)
            ->whereIn('scene_key', $script->characterSceneIds())
            ->get()
            ->keyBy('scene_key');
        $reset = [];

        foreach ($script->characterScenes as $scene) {
            $step = $done->get($scene->sceneId);
            $asset = $this->assets->latest($video, $scene->sceneId);

            if (! $step instanceof PipelineStep || $asset === null || SceneImageMarkers::isQueued((string) $step->getKey())) {
                continue;
            }

            $meta = SceneImageAssets::meta($asset);
            $slot = $slots[$scene->sceneId] ?? null;
            $choice = $choices[$scene->sceneId];

            if (($meta['manual'] ?? false) === true) {
                $this->refreshSlot($asset, $slot);

                continue;
            }

            if (($meta['kind'] ?? null) === CharacterChoice::KIND_CLIP) {
                $clip = is_string($meta['clip_id'] ?? null) ? $script->character->clips()->find($meta['clip_id']) : null;

                if ($clip instanceof CharacterClip && self::fileExists($clip->disk, $clip->path) && CharacterClipChooser::matches($scene, $slot, $clip, $video->kind)) {
                    $this->refreshSlot($asset, $slot);

                    continue;
                }
            } elseif (! $choice->isClip()) {
                continue;
            }

            $step->forceFill([
                'status' => PipelineStepStatus::Pending,
                'error' => null,
                'finished_at' => null,
                'estimated_cost_usd' => $choice->isClip() ? CostMath::amount('0') : $this->imageEstimate($video, $scene),
            ])->save();
            $reset[] = (string) $step->getKey();
        }

        return $reset;
    }

    /**
     * pt_BR warning for a manual clip shorter than its scene allows (shorter than slot / 1.25: the render slows it to
     * 0.8× and holds the last frame), null otherwise.
     */
    public static function manualClipWarning(?Asset $asset): ?string
    {
        if ($asset === null) {
            return null;
        }

        $meta = SceneImageAssets::meta($asset);
        $slot = $meta['slot_ms'] ?? null;
        $frames = $meta['frames'] ?? null;
        $fps = $meta['fps'] ?? null;
        $duration = $meta['duration_ms'] ?? null;

        if (($meta['kind'] ?? null) !== CharacterChoice::KIND_CLIP || ($meta['manual'] ?? false) !== true || ! is_int($slot)) {
            return null;
        }

        // The rule runs on the playing length the render uses (frames / fps, T18h); assets written before that only
        // have the container duration.
        if (is_int($frames) && $frames >= 1 && (is_int($fps) || is_float($fps)) && $fps > 0) {
            if (CharacterClipChooser::coversSlot($frames, (float) $fps, $slot)) {
                return null;
            }

            $lengthMs = $frames * 1000 / $fps;
        } elseif (is_int($duration)) {
            if ($duration * 5 >= $slot * 4) {
                return null;
            }

            $lengthMs = (float) $duration;
        } else {
            return null;
        }

        return sprintf(
            'O clipe escolhido (%s s) é mais curto que a cena (%s s): no vídeo ele toca em câmera lenta (0,8×) e a última imagem fica parada até o fim da cena.',
            number_format($lengthMs / 1000, 1, ',', '.'),
            number_format($slot / 1000, 1, ',', '.'),
        );
    }

    /**
     * The video's current asset of a scene and whether it is a bank clip.
     */
    public function current(Video $video, string $sceneId): ?Asset
    {
        return $this->assets->latest($video, $sceneId);
    }

    public static function isClip(?Asset $asset): bool
    {
        return $asset !== null && $asset->type === AssetType::Visual && (SceneImageAssets::meta($asset)['kind'] ?? null) === CharacterChoice::KIND_CLIP;
    }

    private static function isManualImage(?Asset $asset): bool
    {
        return $asset !== null && (SceneImageAssets::meta($asset)['kind'] ?? null) === CharacterChoice::KIND_IMAGE
            && (SceneImageAssets::meta($asset)['manual'] ?? false) === true;
    }

    /**
     * What the stored assets say about the scenes: the manual choices (scene id → clip id of a manual clip, or null for
     * a manual image) and the clips stored on the finished automatic steps (scene id → clip id), which the chooser uses
     * as the real neighbours of a scene (L1).
     *
     * @param  list<string>  $ignoreManual  scene ids whose manual flag is ignored
     * @return array{0: array<string, string|null>, 1: array<string, string>}
     */
    private function stored(Video $video, VisualScript $script, array $ignoreManual = []): array
    {
        $assets = Asset::query()
            ->where('video_id', $video->getKey())
            ->where('type', AssetType::Visual)
            ->whereIn('scene_key', $script->characterSceneIds())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'scene_key', 'meta', 'created_at']);

        $done = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Visual)
            ->where('status', PipelineStepStatus::Done)
            ->whereIn('scene_key', $script->characterSceneIds())
            ->pluck('scene_key')
            ->map(static fn (mixed $key): string => (string) $key)
            ->all();

        $latest = [];
        foreach ($assets as $asset) {
            $latest[(string) $asset->scene_key] ??= $asset;
        }

        $manual = [];
        $fixed = [];
        foreach ($latest as $sceneId => $asset) {
            $meta = SceneImageAssets::meta($asset);
            $kind = $meta['kind'] ?? null;
            $clipId = is_string($meta['clip_id'] ?? null) ? $meta['clip_id'] : null;

            if (($meta['manual'] ?? false) === true) {
                if (in_array($sceneId, $ignoreManual, true)) {
                    continue;
                }

                if ($kind === CharacterChoice::KIND_CLIP && $clipId !== null) {
                    $manual[$sceneId] = $clipId;
                } elseif ($kind === CharacterChoice::KIND_IMAGE) {
                    $manual[$sceneId] = null;
                }
            } elseif ($kind === CharacterChoice::KIND_CLIP && $clipId !== null && in_array($sceneId, $done, true)) {
                $fixed[$sceneId] = $clipId;
            }
        }

        return [$manual, $fixed];
    }

    /**
     * Points the video's scene to the choice's clip (replacing its previous asset of the scene) and marks the step
     * `done`, in one transaction that first reads the clip again with a lock: a clip deleted since it was chosen
     * ({@see CharacterClips::delete()} locks the same row) is not attached. When the video's current asset already is
     * that choice, only the step is marked (and the asset's `slot_ms` refreshed).
     *
     * @return bool false when the clip is no longer in the bank (nothing changed)
     */
    private function attachClip(Video $video, PipelineStep $step, CharacterChoice $choice): bool
    {
        $sceneId = $choice->sceneId;
        $stepId = (string) $step->getKey();
        $chosen = $choice->clip;

        if ($chosen === null) {
            return false;
        }

        if ($chosen->disk !== SceneImageAssets::DISK) {
            $this->images->fail($step, sprintf('O clipe %s não está no disco local.', $chosen->label ?? $chosen->getKey()));

            return true;
        }

        $removed = DB::transaction(function () use ($video, $step, $choice, $chosen, $sceneId): ?array {
            $clip = CharacterClip::query()->whereKey($chosen->getKey())->lockForUpdate()->first();

            if ($clip === null) {
                return null;
            }

            $current = $this->assets->latest($video, $sceneId);
            $sameChoice = $current !== null && $current->input_hash === $choice->inputHash
                && (SceneImageAssets::meta($current)['manual'] ?? false) === $choice->manual;

            if ($sameChoice) {
                $this->refreshSlot($current, $choice->slotMs);
                $removed = [];
            } else {
                $removed = $this->assets->attach($video, $step, $sceneId, $choice->inputHash, $clip->path, $clip->sha256, [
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
                    'slot_ms' => $choice->slotMs,
                    'manual' => $choice->manual,
                    'fallback' => $choice->fallback,
                    'source_type' => CharacterPromptBuilder::SOURCE_TYPE,
                    'reused_from_asset_id' => null,
                    'cost_ledger_ids' => [],
                ]);
            }

            $step->forceFill([
                'status' => PipelineStepStatus::Done,
                'error' => null,
                'estimated_cost_usd' => '0',
                'finished_at' => now(),
            ])->save();

            return $removed;
        });

        if ($removed === null) {
            return false;
        }

        SceneImageMarkers::clearRedo($stepId);
        SceneImageMarkers::clearUseImage($stepId);
        SceneImageMarkers::clearUnreadable($stepId);
        $this->assets->deleteUnreferencedFiles($removed);

        return true;
    }

    /**
     * Stores the scene's current slot in the clip asset's meta (what the warning of a short manual clip reads).
     */
    private function refreshSlot(Asset $asset, ?int $slotMs): void
    {
        $meta = SceneImageAssets::meta($asset);

        if (($meta['kind'] ?? null) !== CharacterChoice::KIND_CLIP || ($meta['slot_ms'] ?? null) === $slotMs) {
            return;
        }

        $asset->forceFill(['meta' => [...$meta, 'slot_ms' => $slotMs]])->save();
    }

    /**
     * Gives a claimed step back (a character scene that turned out to need the image path, or to wait for the audio).
     */
    private function releaseClaim(PipelineStep $step): void
    {
        PipelineStep::query()
            ->whereKey($step->getKey())
            ->where('status', PipelineStepStatus::Running->value)
            ->update(['status' => PipelineStepStatus::Pending->value, 'started_at' => null]);
    }

    /**
     * Estimate of the scene's automatic resolution: a clip costs nothing; an image costs its estimate unless it exists.
     *
     * @param  list<string>  $ignoreManual
     */
    private function estimateOf(Video $video, VisualScript $script, CharacterScene $scene, array $ignoreManual = []): ?string
    {
        $choice = ($this->choices($video, $script, allowEstimate: true, ignoreManual: $ignoreManual) ?? [])[$scene->sceneId] ?? null;

        return $choice !== null && $choice->isClip() ? CostMath::amount('0') : $this->imageEstimate($video, $scene);
    }

    private function imageEstimate(Video $video, CharacterScene $scene): ?string
    {
        if ($this->assets->findReusable($scene->prompt->inputHash(), $video, $scene->sceneId) !== null) {
            return CostMath::amount('0');
        }

        try {
            return $this->images->estimateFor($scene->prompt);
        } catch (MissingPriceException|InvalidArgumentException) {
            return null;
        }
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
