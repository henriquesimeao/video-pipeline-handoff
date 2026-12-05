<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Scene alignment files in the T09 §1 format, for the caption tests.
 */
final class AlignmentFixtures
{
    /**
     * An alignment file for `$narration`, sent as `$prefix . $narration`. Every character of the text sent lasts
     * `$msPerChar` ms, back to back from 0; `duration_ms` defaults to the end of the last character.
     *
     * @param  'alignment'|'normalized_alignment'|null  $timedAs  where the timings go (null: no timings)
     * @return array<string, mixed>
     */
    public static function file(
        string $sceneId,
        string $narration,
        string $section = 'Intro',
        string $prefix = '',
        int $msPerChar = 50,
        ?int $durationMs = null,
        ?string $timedAs = 'alignment',
    ): array {
        $textSent = $prefix.$narration;
        $characters = mb_str_split($textSent);

        $file = [
            'version' => 1,
            'scene_id' => $sceneId,
            'section' => $section,
            'narration' => $narration,
            'text_sent' => $textSent,
            'tag_prefix_length' => mb_strlen($prefix),
            'duration_ms' => $durationMs ?? count($characters) * $msPerChar,
            'request_id' => "req-{$sceneId}",
            'alignment' => null,
            'normalized_alignment' => null,
        ];

        if ($timedAs !== null) {
            $file[$timedAs] = self::evenTimings($characters, $msPerChar);
        }

        return $file;
    }

    /**
     * @param  list<string>  $characters
     * @return array{characters: list<string>, character_start_times_seconds: list<float>, character_end_times_seconds: list<float>}
     */
    public static function evenTimings(array $characters, int $msPerChar = 50): array
    {
        $starts = [];
        $ends = [];

        foreach (array_keys($characters) as $index) {
            $starts[] = $index * $msPerChar / 1000;
            $ends[] = ($index + 1) * $msPerChar / 1000;
        }

        return [
            'characters' => $characters,
            'character_start_times_seconds' => $starts,
            'character_end_times_seconds' => $ends,
        ];
    }

    /**
     * @param  array<string, mixed>  $file
     */
    public static function json(array $file): string
    {
        return json_encode($file, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Two scenes in different sections, 50 ms per character: `s001` (2 850 ms, with a 10-character audio tag) and
     * `s002` (3 250 ms). With the default pauses `s002` starts at 3 550 ms. Expected output:
     * {@see self::EXAMPLE_SRT} and {@see self::EXAMPLE_VTT}.
     *
     * @return list<array<string, mixed>>
     */
    public static function exampleScenes(): array
    {
        return [
            self::file('s001', 'Ever wondered why? Elevators almost never fall.', section: 'Intro', prefix: '[curious] '),
            self::file('s002', 'In 1854, a mechanic named Elisha Otis ordered the rope to be cut.', section: 'The safety brake'),
        ];
    }

    public const string EXAMPLE_SRT = <<<'SRT'
        1
        00:00:00,500 --> 00:00:01,400
        Ever wondered why?

        2
        00:00:01,450 --> 00:00:02,850
        Elevators almost never fall.

        3
        00:00:03,550 --> 00:00:06,800
        In 1854, a mechanic named Elisha
        Otis ordered the rope to be cut.

        SRT;

    public const string EXAMPLE_VTT = <<<'VTT'
        WEBVTT

        00:00:00.500 --> 00:00:01.400
        Ever wondered why?

        00:00:01.450 --> 00:00:02.850
        Elevators almost never fall.

        00:00:03.550 --> 00:00:06.800
        In 1854, a mechanic named Elisha
        Otis ordered the rope to be cut.

        VTT;
}
