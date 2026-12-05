<?php

declare(strict_types=1);

namespace App\Domain\Captions;

use App\Domain\Channels\ChannelAudioStyle;

/**
 * Words of the whole narration with absolute times, using the pause rule shared with the narration file
 * (T09 §1, decision 55): before scene i > 0 there is a silence of `pause_section_change_ms` when its section differs
 * from scene i−1's, else `pause_between_scenes_ms`. A scene starts after the previous scenes' `duration_ms` and pauses.
 */
final class CaptionTimeline
{
    /**
     * @param  list<SceneAlignmentFile>  $scenesInOrder
     * @return list<Word>
     */
    public static function build(array $scenesInOrder, ChannelAudioStyle $style): array
    {
        $offsets = self::offsets($scenesInOrder, $style);
        $words = [];

        foreach ($scenesInOrder as $index => $scene) {
            foreach (WordTimings::fromScene($scene) as $word) {
                $words[] = $word->shifted($offsets[$index]);
            }
        }

        return $words;
    }

    /**
     * Start of every scene in the narration, in milliseconds.
     *
     * @param  list<SceneAlignmentFile>  $scenesInOrder
     * @return list<int>
     */
    public static function offsets(array $scenesInOrder, ChannelAudioStyle $style): array
    {
        $offsets = [];
        $position = 0;

        foreach ($scenesInOrder as $index => $scene) {
            if ($index > 0) {
                $position += self::pauseBefore($scenesInOrder[$index - 1], $scene, $style);
            }

            $offsets[] = $position;
            $position += $scene->durationMs;
        }

        return $offsets;
    }

    /**
     * Length of the whole narration: scene durations plus pauses (`videos.duration_ms`).
     *
     * @param  list<SceneAlignmentFile>  $scenesInOrder
     */
    public static function totalDurationMs(array $scenesInOrder, ChannelAudioStyle $style): int
    {
        if ($scenesInOrder === []) {
            return 0;
        }

        $offsets = self::offsets($scenesInOrder, $style);

        return $offsets[array_key_last($offsets)] + $scenesInOrder[array_key_last($scenesInOrder)]->durationMs;
    }

    private static function pauseBefore(SceneAlignmentFile $previous, SceneAlignmentFile $scene, ChannelAudioStyle $style): int
    {
        return $scene->section !== $previous->section ? $style->pauseSectionChangeMs : $style->pauseBetweenScenesMs;
    }
}
