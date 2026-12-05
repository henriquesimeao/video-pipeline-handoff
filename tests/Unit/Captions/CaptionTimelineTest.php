<?php

declare(strict_types=1);

use App\Domain\Captions\CaptionTimeline;
use App\Domain\Captions\SceneAlignmentFile;
use App\Domain\Captions\Word;
use App\Domain\Channels\ChannelAudioStyle;
use Tests\Support\AlignmentFixtures;

/**
 * Three scenes: two in "Intro" (1 000 and 2 000 ms), then one in "Brake" (1 500 ms).
 *
 * @return list<SceneAlignmentFile>
 */
function threeScenes(): array
{
    return array_map(
        static fn (array $file): SceneAlignmentFile => SceneAlignmentFile::fromJson(AlignmentFixtures::json($file)),
        [
            AlignmentFixtures::file('s001', 'One two', section: 'Intro', durationMs: 1_000),
            AlignmentFixtures::file('s002', 'Three', section: 'Intro', durationMs: 2_000),
            AlignmentFixtures::file('s003', 'Four', section: 'Brake', durationMs: 1_500),
        ],
    );
}

it('offsets scenes by the previous durations and the default pauses (300 / 700 ms)', function (): void {
    $style = new ChannelAudioStyle;

    expect(CaptionTimeline::offsets(threeScenes(), $style))->toBe([0, 1_300, 4_000])
        ->and(CaptionTimeline::totalDurationMs(threeScenes(), $style))->toBe(5_500);
});

it('uses the channel pauses', function (): void {
    $style = new ChannelAudioStyle(pauseBetweenScenesMs: 0, pauseSectionChangeMs: 1_000);

    expect(CaptionTimeline::offsets(threeScenes(), $style))->toBe([0, 1_000, 4_000])
        ->and(CaptionTimeline::totalDurationMs(threeScenes(), $style))->toBe(5_500);
});

it('gives the words absolute times and their scene id', function (): void {
    $words = CaptionTimeline::build(threeScenes(), new ChannelAudioStyle);

    expect(array_map(static fn (Word $word): array => [$word->sceneId, $word->text, $word->startMs, $word->endMs], $words))
        ->toBe([
            ['s001', 'One', 0, 150],
            ['s001', 'two', 200, 350],
            ['s002', 'Three', 1_300, 1_550],
            ['s003', 'Four', 4_000, 4_200],
        ]);
});

it('handles an empty list', function (): void {
    expect(CaptionTimeline::build([], new ChannelAudioStyle))->toBe([])
        ->and(CaptionTimeline::offsets([], new ChannelAudioStyle))->toBe([])
        ->and(CaptionTimeline::totalDurationMs([], new ChannelAudioStyle))->toBe(0);
});
