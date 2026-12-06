<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Scripts\ScriptChecksum;
use App\Enums\VideoKind;
use App\Models\CharacterClip;

/**
 * Chooses the clip of each character scene of a video (decision 104). Pure: the same scenes, slots, clips and manual
 * choices always give the same result, whatever order the jobs run in.
 *
 * Candidates of a scene: the `reusable` clips of the bank whose `codes` contain every code of the scene
 * (case-insensitive; a scene without codes matches any clip), whose duration covers the scene's slot with a
 * slowdown of at most 1.25× (`frames / fps ≥ slot / 1.25`, the clip's playing length, not its container
 * `duration_ms`; a scene whose slot is unknown accepts no clip), and, for a
 * long (16:9) video, that are landscape (`width / height ≥ 1.5`; portrait clips are for Shorts, L11). Among them,
 * deterministically:
 * 0. a scene without codes (none given, or none that the character has) prefers the clips without codes (neutral);
 *    with none, it takes any candidate and records the `fallback` (L4);
 * 1. a clip not used by an adjacent scene of the video: the scene right before it (as chosen in this same pass, or the
 *    clip stored on its finished step: {@see $fixed}, L1) and the scene right after it when that one has a manual
 *    clip or a stored one;
 * 2. then the shortest playing length (`frames / fps`);
 * 3. then the lowest id.
 * No candidate → the reference image. A manual choice (a clip of the bank, even a non-matching or non-reusable one;
 * or the image) always wins; a manual clip that left the bank falls back to the automatic choice.
 *
 * The scenes are walked in script order, so the choice of a scene depends only on the scenes before it, the stored
 * choices of finished steps and the manual choices.
 */
final class CharacterClipChooser
{
    /** Longest slowdown of a clip to fill its slot: duration × 5/4 ≥ slot. */
    private const int SLOWDOWN_NUMERATOR = 5;

    private const int SLOWDOWN_DENOMINATOR = 4;

    /** Smallest `width / height` of a clip for a long video (a 16:9 video; 4:3 and portrait clips are out). */
    public const float MIN_LANDSCAPE_RATIO = 1.5;

    /**
     * @param  list<CharacterScene>  $scenes  the video's character scenes, in script order
     * @param  array<string, int>  $slotsMs  scene id → slot length in ms
     * @param  list<CharacterClip>  $clips  every clip of the bank whose file is on disk
     * @param  array<string, string|null>  $manual  scene id → id of the manual clip, or null for a manual image
     * @param  array<string, string>  $fixed  scene id → id of the clip stored on its finished (non-manual) step; used
     *                                        only to know which clips the neighbours really use
     * @return array<string, CharacterChoice> scene id → choice
     */
    public static function choose(string $channelId, array $scenes, array $slotsMs, array $clips, array $manual, array $fixed = [], VideoKind $kind = VideoKind::Long): array
    {
        $byId = [];
        foreach ($clips as $clip) {
            $byId[(string) $clip->getKey()] = $clip;
        }

        $indexes = [];
        foreach ($scenes as $scene) {
            $indexes[$scene->index] = $scene->sceneId;
        }

        $choices = [];
        foreach ($scenes as $scene) {
            $slot = $slotsMs[$scene->sceneId] ?? null;

            if (array_key_exists($scene->sceneId, $manual)) {
                $manualClip = $manual[$scene->sceneId] === null ? null : ($byId[$manual[$scene->sceneId]] ?? null);

                if ($manual[$scene->sceneId] === null) {
                    $choices[$scene->sceneId] = self::image($scene, $slot, true);

                    continue;
                }

                if ($manualClip !== null) {
                    $choices[$scene->sceneId] = self::clip($channelId, $scene, $manualClip, $slot, true);

                    continue;
                }
            }

            $adjacent = [];
            $previous = $indexes[$scene->index - 1] ?? null;
            if ($previous !== null) {
                $used = $fixed[$previous] ?? (($choices[$previous] ?? null)?->isClip() === true ? (string) $choices[$previous]->clip?->getKey() : null);

                if ($used !== null) {
                    $adjacent[] = $used;
                }
            }
            $next = $indexes[$scene->index + 1] ?? null;
            if ($next !== null) {
                $used = is_string($manual[$next] ?? null) && isset($byId[$manual[$next]]) ? $manual[$next] : ($fixed[$next] ?? null);

                if ($used !== null) {
                    $adjacent[] = $used;
                }
            }

            $best = self::best($scene, $slot, $clips, $adjacent, $kind);
            $choices[$scene->sceneId] = $best === null ? self::image($scene, $slot, false) : self::clip($channelId, $scene, $best, $slot, false);
        }

        return $choices;
    }

    /**
     * Whether the clip may fill the scene: reusable, with every code of the scene, long enough for the slot (a scene
     * without a known slot accepts none), and landscape for a long video.
     */
    public static function matches(CharacterScene $scene, ?int $slotMs, CharacterClip $clip, VideoKind $kind = VideoKind::Long): bool
    {
        if (! $clip->reusable || $slotMs === null) {
            return false;
        }

        if ($kind === VideoKind::Long && ($clip->height < 1 || $clip->width / $clip->height < self::MIN_LANDSCAPE_RATIO)) {
            return false;
        }

        $codes = $clip->normalisedCodes();
        foreach ($scene->codes as $code) {
            if (! in_array(strtoupper($code), $codes, true)) {
                return false;
            }
        }

        return self::coversSlot($clip->frames, $clip->fpsValue(), $slotMs);
    }

    /**
     * The 1.25× rule on frames (T18h): a clip of `frames` at `fps` covers the slot when `frames / fps × 1.25 ≥ slot`,
     * i.e. `frames × 5000 ≥ slot × 4 × fps` (no division). The render service reads the clip's length the same way
     * (`clip_frames / clip_fps`), so the choice and the render agree; the container duration is not used.
     */
    public static function coversSlot(int $frames, float $fps, int $slotMs): bool
    {
        return $frames >= 1 && $fps > 0 && $frames * self::SLOWDOWN_NUMERATOR * 1000 >= $slotMs * self::SLOWDOWN_DENOMINATOR * $fps;
    }

    /**
     * Hash of a clip choice: channel, scene, clip id and the clip's sha256 (part of the scene's input hash).
     */
    public static function clipHash(string $channelId, string $sceneId, CharacterClip $clip): string
    {
        return ScriptChecksum::forPayload([
            'channel_id' => $channelId,
            'scene_id' => $sceneId,
            'kind' => CharacterChoice::KIND_CLIP,
            'clip_id' => (string) $clip->getKey(),
            'clip_sha256' => $clip->sha256,
        ]);
    }

    /**
     * @param  list<CharacterClip>  $clips
     * @param  list<string>  $adjacent  clip ids used by the adjacent scenes
     */
    private static function best(CharacterScene $scene, ?int $slotMs, array $clips, array $adjacent, VideoKind $kind): ?CharacterClip
    {
        $candidates = array_values(array_filter($clips, static fn (CharacterClip $clip): bool => self::matches($scene, $slotMs, $clip, $kind)));

        if ($scene->codes === []) {
            $neutral = array_values(array_filter($candidates, static fn (CharacterClip $clip): bool => $clip->normalisedCodes() === []));
            $candidates = $neutral === [] ? $candidates : $neutral;
        }

        usort($candidates, static fn (CharacterClip $a, CharacterClip $b): int => [
            in_array((string) $a->getKey(), $adjacent, true) ? 1 : 0,
            $a->playbackMs(),
            (string) $a->getKey(),
        ] <=> [
            in_array((string) $b->getKey(), $adjacent, true) ? 1 : 0,
            $b->playbackMs(),
            (string) $b->getKey(),
        ]);

        return $candidates[0] ?? null;
    }

    private static function clip(string $channelId, CharacterScene $scene, CharacterClip $clip, ?int $slotMs, bool $manual): CharacterChoice
    {
        $fallback = ! $manual && $scene->codes === [] && $clip->normalisedCodes() !== [] ? CharacterChoice::FALLBACK_NO_NEUTRAL_CLIP : null;

        return new CharacterChoice($scene->sceneId, CharacterChoice::KIND_CLIP, $clip, $manual, $slotMs, self::clipHash($channelId, $scene->sceneId, $clip), $fallback);
    }

    private static function image(CharacterScene $scene, ?int $slotMs, bool $manual): CharacterChoice
    {
        return new CharacterChoice($scene->sceneId, CharacterChoice::KIND_IMAGE, null, $manual, $slotMs, $scene->prompt->inputHash());
    }
}
