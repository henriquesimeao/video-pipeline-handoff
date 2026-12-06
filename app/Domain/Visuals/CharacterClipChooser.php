<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Scripts\ScriptChecksum;
use App\Models\CharacterClip;

/**
 * Chooses the clip of each character scene of a video (decision 104). Pure: the same scenes, slots, clips and manual
 * choices always give the same result, whatever order the jobs run in.
 *
 * Candidates of a scene: the `reusable` clips of the bank whose `codes` contain every code of the scene
 * (case-insensitive; a scene without codes matches any clip) and whose duration covers the scene's slot with a
 * slowdown of at most 1.25× (`duration ≥ slot / 1.25`). Among them, deterministically:
 * 1. a clip not used by an adjacent scene of the video (the scene right before it in the script, as chosen in this
 *    same pass, and the scene right after it when that one has a manual clip);
 * 2. then the shortest duration;
 * 3. then the lowest id.
 * No candidate → the reference image. A manual choice (a clip of the bank, even a non-matching or non-reusable one;
 * or the image) always wins; a manual clip that left the bank falls back to the automatic choice.
 *
 * The scenes are walked in script order, so the choice of a scene depends only on the scenes before it and the manual
 * choices.
 */
final class CharacterClipChooser
{
    /** Longest slowdown of a clip to fill its slot: duration × 5/4 ≥ slot. */
    private const int SLOWDOWN_NUMERATOR = 5;

    private const int SLOWDOWN_DENOMINATOR = 4;

    /**
     * @param  list<CharacterScene>  $scenes  the video's character scenes, in script order
     * @param  array<string, int>  $slotsMs  scene id → slot length in ms
     * @param  list<CharacterClip>  $clips  every clip of the bank whose file is on disk
     * @param  array<string, string|null>  $manual  scene id → id of the manual clip, or null for a manual image
     * @return array<string, CharacterChoice> scene id → choice
     */
    public static function choose(string $channelId, array $scenes, array $slotsMs, array $clips, array $manual): array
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
            if ($previous !== null && ($choices[$previous] ?? null)?->isClip() === true) {
                $adjacent[] = (string) $choices[$previous]->clip?->getKey();
            }
            $next = $indexes[$scene->index + 1] ?? null;
            if ($next !== null && is_string($manual[$next] ?? null) && isset($byId[$manual[$next]])) {
                $adjacent[] = (string) $manual[$next];
            }

            $best = self::best($scene, $slot, $clips, $adjacent);
            $choices[$scene->sceneId] = $best === null ? self::image($scene, $slot, false) : self::clip($channelId, $scene, $best, $slot, false);
        }

        return $choices;
    }

    /**
     * Whether the clip may fill the scene: reusable, with every code of the scene, long enough for the slot.
     */
    public static function matches(CharacterScene $scene, ?int $slotMs, CharacterClip $clip): bool
    {
        if (! $clip->reusable) {
            return false;
        }

        $codes = $clip->normalisedCodes();
        foreach ($scene->codes as $code) {
            if (! in_array(strtoupper($code), $codes, true)) {
                return false;
            }
        }

        return $slotMs === null || $clip->duration_ms * self::SLOWDOWN_NUMERATOR >= $slotMs * self::SLOWDOWN_DENOMINATOR;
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
    private static function best(CharacterScene $scene, ?int $slotMs, array $clips, array $adjacent): ?CharacterClip
    {
        $candidates = array_values(array_filter($clips, static fn (CharacterClip $clip): bool => self::matches($scene, $slotMs, $clip)));

        usort($candidates, static fn (CharacterClip $a, CharacterClip $b): int => [
            in_array((string) $a->getKey(), $adjacent, true) ? 1 : 0,
            $a->duration_ms,
            (string) $a->getKey(),
        ] <=> [
            in_array((string) $b->getKey(), $adjacent, true) ? 1 : 0,
            $b->duration_ms,
            (string) $b->getKey(),
        ]);

        return $candidates[0] ?? null;
    }

    private static function clip(string $channelId, CharacterScene $scene, CharacterClip $clip, ?int $slotMs, bool $manual): CharacterChoice
    {
        return new CharacterChoice($scene->sceneId, CharacterChoice::KIND_CLIP, $clip, $manual, $slotMs, self::clipHash($channelId, $scene->sceneId, $clip));
    }

    private static function image(CharacterScene $scene, ?int $slotMs, bool $manual): CharacterChoice
    {
        return new CharacterChoice($scene->sceneId, CharacterChoice::KIND_IMAGE, null, $manual, $slotMs, $scene->prompt->inputHash());
    }
}
