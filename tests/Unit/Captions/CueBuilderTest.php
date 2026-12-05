<?php

declare(strict_types=1);

use App\Domain\Captions\Cue;
use App\Domain\Captions\CueBuilder;
use App\Domain\Captions\Word;

/**
 * Words laid out back to back: each lasts `$msPerWord`, with `$gapMs` between them, from `$startMs`.
 *
 * @param  list<string>  $texts
 * @return list<Word>
 */
function timedWords(array $texts, int $msPerWord = 200, int $gapMs = 0, int $startMs = 0, string $sceneId = 's001'): array
{
    $words = [];
    $position = $startMs;

    foreach ($texts as $text) {
        $words[] = new Word($sceneId, $text, $position, $position + $msPerWord);
        $position += $msPerWord + $gapMs;
    }

    return $words;
}

/**
 * @param  list<Cue>  $cues
 * @return list<array{int, int, list<string>}>
 */
function cueRows(array $cues): array
{
    return array_map(static fn (Cue $cue): array => [$cue->startMs, $cue->endMs, $cue->lines], $cues);
}

it('keeps a short text on one line', function (): void {
    expect(CueBuilder::layout(timedWords(['Ever', 'wondered', 'why'])))->toBe(['Ever wondered why']);
});

it('splits a long text in two balanced lines', function (): void {
    $words = timedWords(explode(' ', 'The quick brown fox jumps over the lazy dog near the river bank'));

    expect(CueBuilder::layout($words))->toBe(['The quick brown fox jumps over', 'the lazy dog near the river bank'])
        ->and(cueRows(CueBuilder::build($words)))->toBe([
            [0, 2_600, ['The quick brown fox jumps over', 'the lazy dog near the river bank']],
        ]);
});

it('says when words do not fit in two lines', function (): void {
    expect(CueBuilder::layout(timedWords(array_fill(0, 13, 'word01'))))->toBeNull();
});

it('splits a long sentence into cues of at most 2 lines of 42 characters', function (): void {
    $texts = array_map(static fn (int $n): string => sprintf('word%02d', $n), range(1, 20));
    $cues = CueBuilder::build(timedWords($texts));

    expect(count($cues))->toBe(2)
        ->and($cues[0]->lines)->toBe([
            'word01 word02 word03 word04 word05 word06',
            'word07 word08 word09 word10 word11 word12',
        ])
        ->and($cues[1]->lines)->toBe(['word13 word14 word15 word16', 'word17 word18 word19 word20']);

    $rebuilt = [];

    foreach ($cues as $cue) {
        expect(count($cue->lines))->toBeLessThanOrEqual(2);

        foreach ($cue->lines as $line) {
            expect(mb_strlen($line))->toBeLessThanOrEqual(42);
            $rebuilt[] = $line;
        }
    }

    expect(implode(' ', $rebuilt))->toBe(implode(' ', $texts));
});

it('caps a cue at 7 seconds', function (): void {
    $cues = CueBuilder::build(timedWords(array_fill(0, 10, 'slow'), msPerWord: 1_000));

    expect(cueRows($cues))->toBe([
        [0, 7_000, ['slow slow slow slow slow slow slow']],
        [7_000, 10_000, ['slow slow slow']],
    ]);
});

it('breaks on a silence of 500 ms or more', function (int $gapMs, int $cueCount): void {
    expect(CueBuilder::build(timedWords(['one', 'two', 'three'], gapMs: $gapMs)))->toHaveCount($cueCount);
})->with([
    'gap of 499 ms' => [499, 1],
    'gap of 500 ms' => [500, 3],
]);

it('never crosses scenes', function (): void {
    $words = [...timedWords(['end', 'of', 'one'], sceneId: 's001'), ...timedWords(['start', 'of', 'two'], startMs: 600, sceneId: 's002')];

    expect(array_map(static fn (Cue $cue): array => [$cue->sceneId, $cue->lines], CueBuilder::build($words)))->toBe([
        ['s001', ['end of one']],
        ['s002', ['start of two']],
    ]);
});

it('breaks after the end of a sentence, closing quotes included', function (): void {
    $cues = CueBuilder::build(timedWords(['“Why?”', 'he', 'asked.', 'Because', 'it', 'works…', 'Really!', 'Yes']));

    expect(array_map(static fn (Cue $cue): array => $cue->lines, $cues))->toBe([
        ['“Why?”'],
        ['he asked.'],
        ['Because it works…'],
        ['Really!'],
        ['Yes'],
    ]);
});

it('breaks after a clause mark only once the cue is over 32 characters', function (): void {
    $short = CueBuilder::build(timedWords(explode(' ', 'Yes, it works; really: fine')));
    $long = CueBuilder::build(timedWords(explode(' ', 'Every day you step into a metal box, hanging on cables')));

    expect(array_map(static fn (Cue $cue): array => $cue->lines, $short))->toBe([['Yes, it works; really: fine']])
        ->and(array_map(static fn (Cue $cue): array => $cue->lines, $long))->toBe([
            ['Every day you step into a metal box,'],
            ['hanging on cables'],
        ]);
});

it('extends short cues into the following gap only', function (): void {
    $words = [new Word('s001', 'Hi.', 0, 200), new Word('s001', 'There.', 600, 900)];

    expect(cueRows(CueBuilder::build($words)))->toBe([[0, 600, ['Hi.']], [600, 1_400, ['There.']]])
        ->and(cueRows(CueBuilder::build($words, timelineEndMs: 1_000)))->toBe([[0, 600, ['Hi.']], [600, 1_000, ['There.']]]);
});

it('extends a short cue to 0.8 s when the gap allows it', function (): void {
    $words = [new Word('s001', 'Hi.', 0, 200), new Word('s001', 'There', 2_000, 2_900)];

    expect(cueRows(CueBuilder::build($words))[0])->toBe([0, 800, ['Hi.']]);
});

it('puts a word longer than a line in a cue of its own', function (): void {
    $url = 'https://example.com/a-very-long-path/that-never-ends';
    $cues = CueBuilder::build(timedWords(['See', $url, 'now']));

    expect(array_map(static fn (Cue $cue): array => $cue->lines, $cues))->toBe([['See'], [$url], ['now']]);
});

it('counts line length in graphemes', function (): void {
    // 20 × "👋🏽" (two code points each) + 19 spaces = 39 graphemes, 59 code points.
    $emoji = timedWords(array_fill(0, 20, '👋🏽'), msPerWord: 50);
    // "é" written as "e" + combining accent: 7 × "cafés" + 6 spaces = 41 graphemes, 48 code points.
    $accents = timedWords(array_fill(0, 7, "cafe\u{0301}s"), msPerWord: 50);

    expect(CueBuilder::length("e\u{0301}👋🏽"))->toBe(2)
        ->and(CueBuilder::layout($emoji))->toHaveCount(1)
        ->and(CueBuilder::layout($accents))->toHaveCount(1)
        ->and(CueBuilder::layout([...$accents, new Word('s001', 'xx', 400, 450)]))->toHaveCount(2);
});

it('never leaves a cue without duration', function (array $words, ?int $timelineEndMs, array $expected): void {
    $cues = CueBuilder::build($words, $timelineEndMs);

    expect(cueRows($cues))->toBe($expected);

    foreach ($cues as $cue) {
        expect($cue->endMs)->toBeGreaterThan($cue->startMs);
    }
})->with([
    'last cue gets the minimum when there is room' => [
        [new Word('s001', 'Hi.', 1_000, 1_000)], 5_000, [[1_000, 1_800, ['Hi.']]],
    ],
    'last cue at the end of the timeline joins the previous one' => [
        [new Word('s001', 'Hello', 0, 500), new Word('s001', 'there.', 500, 1_000), new Word('s001', 'Bye.', 2_000, 2_000)],
        2_000,
        [[0, 2_000, ['Hello there. Bye.']]],
    ],
    'middle cue with no room joins the previous one' => [
        [new Word('s001', 'One.', 0, 1_000), new Word('s001', 'Two.', 1_500, 1_500), new Word('s001', 'Three.', 1_500, 2_500)],
        null,
        [[0, 1_500, ['One. Two.']], [1_500, 2_500, ['Three.']]],
    ],
    'first cue with no room joins the next one' => [
        [new Word('s001', 'Hi.', 0, 0), new Word('s001', 'There.', 0, 1_000)],
        null,
        [[0, 1_000, ['Hi. There.']]],
    ],
    'a lone cue with no room still lasts the minimum' => [
        [new Word('s001', 'Hi.', 500, 500)], 500, [[500, 1_300, ['Hi.']]],
    ],
]);

it('returns no cue for no words', function (): void {
    expect(CueBuilder::build([]))->toBe([]);
});
