<?php

declare(strict_types=1);

use App\Domain\Render\ScenePlanner;
use App\Domain\Render\SceneTiming;

/**
 * The example's timing: six scenes of 500 ms, pauses 0/700/300/700/300/700 (section changes are 700 ms), 1 s tail.
 *
 * @return list<SceneTiming>
 */
function exampleTimeline(int $tailMs = 1_000): array
{
    return ScenePlanner::timeline(array_fill(0, 6, 500), [0, 700, 300, 700, 300, 700], 30, 350, $tailMs);
}

it('cuts in the middle of each pause, from 0 to the end of the narration plus the tail', function (): void {
    $timeline = exampleTimeline();

    // Narrations: 0–500, 1200–1700, 2000–2500, 3200–3700, 4000–4500, 5200–5700; the video ends at 5700 + 1000.
    expect(array_map(fn (SceneTiming $t): array => [$t->startMs, $t->endMs], $timeline))->toBe([
        [0.0, 850.0], [850.0, 1850.0], [1850.0, 2850.0], [2850.0, 3850.0], [3850.0, 4850.0], [4850.0, 6700.0],
    ])->and(array_map(fn (SceneTiming $t): array => [$t->audioStartMs, $t->audioEndMs], $timeline))->toBe([
        [0, 500], [1200, 1700], [2000, 2500], [3200, 3700], [4000, 4500], [5200, 5700],
    ]);
});

it('aligns the cuts to frames (half up) so the frames add up to the narration plus the tail', function (): void {
    $timeline = exampleTimeline();

    // 850 ms × 30 / 1000 = 25.5 → 26; 1850 → 55.5 → 56; … 6700 → 201.
    expect(array_map(fn (SceneTiming $t): int => $t->startFrame, $timeline))->toBe([0, 26, 56, 86, 116, 146])
        ->and(array_map(fn (SceneTiming $t): int => $t->frames, $timeline))->toBe([26, 30, 30, 30, 30, 55])
        ->and(array_sum(array_map(fn (SceneTiming $t): int => $t->frames, $timeline)))->toBe(201)
        ->and($timeline[0]->durationSeconds(30))->toBe('0.866667')
        ->and($timeline[1]->durationSeconds(30))->toBe('1')
        ->and($timeline[5]->durationSeconds(30))->toBe('1.833333');
});

it('fades for half of each pause: none at the start, min(max fade, tail) at the end', function (): void {
    $shortTail = exampleTimeline(200);
    $noTail = exampleTimeline(0);

    expect(array_map(fn (SceneTiming $t): int => $t->fadeInMs, exampleTimeline()))->toBe([0, 350, 150, 350, 150, 350])
        ->and(array_map(fn (SceneTiming $t): int => $t->fadeOutMs, exampleTimeline()))->toBe([350, 150, 350, 150, 350, 350])
        ->and($shortTail[5]->fadeOutMs)->toBe(200)
        ->and($noTail[5]->fadeOutMs)->toBe(0)
        ->and($noTail[5]->endMs)->toBe(5700.0);
});

it('caps each fade at the maximum for long pauses and halves odd pauses down', function (): void {
    $timeline = ScenePlanner::timeline([1000, 1000, 1000], [0, 5000, 333], 30);

    expect($timeline[0]->fadeOutMs)->toBe(350)
        ->and($timeline[1]->fadeInMs)->toBe(350)
        ->and($timeline[1]->fadeOutMs)->toBe(166)
        ->and($timeline[2]->fadeInMs)->toBe(166)
        // Cut between scene 1 (ends at 7000) and 2 (starts at 7333): 7166.5 ms.
        ->and($timeline[1]->endMs)->toBe(7166.5)
        ->and($timeline[2]->startMs)->toBe(7166.5);
});

it('keeps the frame sum exact for 50 scenes with fractional lengths', function (): void {
    $durations = [];
    $pauses = [];
    for ($i = 0; $i < 50; $i++) {
        $durations[] = 1_013 + ($i * 7_919) % 9_973;
        $pauses[] = $i === 0 ? 0 : [300, 700, 333, 0, 5000][$i % 5];
    }

    $timeline = ScenePlanner::timeline($durations, $pauses, 30, 350, 1_000);
    $videoMs = array_sum($durations) + array_sum($pauses) + 1_000;
    $expected = intdiv($videoMs * 30 + 500, 1000);

    $position = 0;
    foreach ($timeline as $timing) {
        expect($timing->startFrame)->toBe($position)
            ->and($timing->frames)->toBeGreaterThan(0)
            ->and(round($timing->frames / 30, 6))->toBe((float) $timing->durationSeconds(30));
        $position += $timing->frames;
    }

    expect($position)->toBe($expected)
        ->and(end($timeline)->endMs)->toBe((float) $videoMs)
        ->and($timeline[0]->startMs)->toBe(0.0)
        ->and($timeline[0]->fadeInMs)->toBe(0)
        ->and(end($timeline)->fadeOutMs)->toBe(350);
});

it('gives a single scene the whole narration and the tail', function (): void {
    $timeline = ScenePlanner::timeline([4_210], [0], 30, 350, 1_000);

    // (4210 + 1000) ms × 30 / 1000 = 156.3 → 156 frames = 5.2 s.
    expect($timeline)->toHaveCount(1)
        ->and($timeline[0]->frames)->toBe(156)
        ->and($timeline[0]->durationSeconds(30))->toBe('5.2')
        ->and($timeline[0]->fadeInMs)->toBe(0)
        ->and($timeline[0]->fadeOutMs)->toBe(350);
});

it('matches the JS reference sceneTimeline() on the golden fixture', function (): void {
    /** @var array{fps: int, cases: list<array{name: string, input: array{durationsMs: list<int>, pausesBeforeMs: list<int>, trailingMs: int, fps: int, maxFadeMs: int}, output: array{scenes: list<array<string, mixed>>, totalFrames: int}}>} $fixture */
    $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/render/scene-timeline.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($fixture['cases'])->toHaveCount(7);

    foreach ($fixture['cases'] as $case) {
        $input = $case['input'];
        $timeline = ScenePlanner::timeline($input['durationsMs'], $input['pausesBeforeMs'], $input['fps'], $input['maxFadeMs'], $input['trailingMs']);

        $php = array_map(fn (SceneTiming $t): array => [
            'cutStartMs' => $t->startMs,
            'cutEndMs' => $t->endMs,
            'startFrame' => $t->startFrame,
            'frames' => $t->frames,
            'dataDuration' => $t->durationSeconds($input['fps']),
            'fadeInMs' => $t->fadeInMs,
            'fadeOutMs' => $t->fadeOutMs,
            'speechStartMs' => $t->audioStartMs,
            'speechEndMs' => $t->audioEndMs,
        ], $timeline);
        $js = array_map(fn (array $scene): array => [
            'cutStartMs' => (float) $scene['cutStartMs'],
            'cutEndMs' => (float) $scene['cutEndMs'],
            'startFrame' => $scene['startFrame'],
            'frames' => $scene['frames'],
            'dataDuration' => $scene['dataDuration'],
            'fadeInMs' => $scene['fadeInMs'],
            'fadeOutMs' => $scene['fadeOutMs'],
            'speechStartMs' => $scene['speechStartMs'],
            'speechEndMs' => $scene['speechEndMs'],
        ], $case['output']['scenes']);

        expect($php)->toBe($js, $case['name'])
            ->and(array_sum(array_column($php, 'frames')))->toBe($case['output']['totalFrames'], $case['name']);
    }
});

it('picks the Ken Burns move from the scene id, always the same one', function (): void {
    $moves = array_map(fn (int $i): string => ScenePlanner::motion(sprintf('s%03d', $i)), range(1, 40));

    expect(ScenePlanner::motion('s005'))->toBe(ScenePlanner::motion('s005'))
        ->and(array_diff($moves, ScenePlanner::MOTIONS))->toBe([])
        ->and(count(array_unique($moves)))->toBe(4);
});
