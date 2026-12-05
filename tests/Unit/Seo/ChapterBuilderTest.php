<?php

declare(strict_types=1);

use App\Domain\Seo\Chapter;
use App\Domain\Seo\ChapterBuilder;
use App\Domain\Seo\SeoBuilder;
use App\Domain\Seo\SeoDescription;

/**
 * @param  list<Chapter>  $chapters
 * @return list<string>
 */
function chapterLines(array $chapters): array
{
    return array_map(static fn (Chapter $chapter): string => $chapter->line(), $chapters);
}

/**
 * @param  list<array{0: string, 1: int}>  $scenes  title and start in seconds
 * @return list<array{title: string, start_ms: int}>
 */
function sceneStarts(array $scenes): array
{
    return array_map(static fn (array $scene): array => ['title' => $scene[0], 'start_ms' => $scene[1] * 1_000], $scenes);
}

it('merges consecutive scenes of the same section and starts at 0:00', function (): void {
    $chapters = ChapterBuilder::build(sceneStarts([
        ['Intro', 0], ['Intro', 8], ['Brake', 20], ['Brake', 40], ['Counterweight', 61], ['Outro', 125],
    ]), 140_000);

    expect(chapterLines($chapters))->toBe(['0:00 Intro', '0:20 Brake', '1:01 Counterweight', '2:05 Outro']);
});

it('merges a chapter shorter than 10 s into the previous one', function (): void {
    $chapters = ChapterBuilder::build(sceneStarts([
        ['Intro', 0], ['Aside', 30], ['Brake', 39], ['Outro', 80],
    ]), 120_000);

    expect(chapterLines($chapters))->toBe(['0:00 Intro', '0:39 Brake', '1:20 Outro']);
});

it('joins neighbours with the same title again after a merge', function (): void {
    $chapters = ChapterBuilder::build(sceneStarts([
        ['Intro', 0], ['Brake', 30], ['Note', 50], ['Brake', 55], ['Weights', 90], ['Outro', 130],
    ]), 160_000);

    expect(chapterLines($chapters))->toBe(['0:00 Intro', '0:30 Brake', '1:30 Weights', '2:10 Outro']);
});

it('merges a short first chapter into the next one, which then starts at 0:00', function (): void {
    $chapters = ChapterBuilder::build(sceneStarts([
        ['Cold open', 0], ['Intro', 5], ['Brake', 30], ['Outro', 60],
    ]), 90_000);

    expect(chapterLines($chapters))->toBe(['0:00 Intro', '0:30 Brake', '1:00 Outro']);
});

it('merges a short last chapter using the video duration', function (): void {
    $starts = sceneStarts([['Intro', 0], ['Brake', 30], ['Weights', 60], ['Outro', 90]]);

    expect(chapterLines(ChapterBuilder::build($starts, 95_000)))->toBe(['0:00 Intro', '0:30 Brake', '1:00 Weights'])
        ->and(chapterLines(ChapterBuilder::build($starts)))->toHaveCount(4);
});

it('keeps chapters of exactly 10 s', function (): void {
    expect(ChapterBuilder::build(sceneStarts([['A', 0], ['B', 10], ['C', 20]]), 30_000))->toHaveCount(3);
});

it('gives no chapters when fewer than 3 remain', function (): void {
    expect(ChapterBuilder::build(sceneStarts([['Intro', 0], ['Outro', 30]]), 60_000))->toBe([])
        ->and(ChapterBuilder::build(sceneStarts([['A', 0], ['B', 30], ['C', 35]]), 40_000))->toBe([])
        ->and(ChapterBuilder::build([], 60_000))->toBe([]);
});

it('puts scenes without a section in the chapter before them', function (): void {
    $chapters = ChapterBuilder::build(sceneStarts([
        ['', 0], ['Intro', 4], ['  ', 20], ['Brake', 30], ["Outro\n ", 60],
    ]), 90_000);

    expect(chapterLines($chapters))->toBe(['0:00 Intro', '0:30 Brake', '1:00 Outro']);
});

it('gives no chapters when no scene has a section', function (): void {
    expect(ChapterBuilder::build(sceneStarts([['', 0], ['', 30], ['', 60]]), 90_000))->toBe([]);
});

it('formats timestamps as m:ss below one hour and h:mm:ss from one hour', function (int $ms, string $timestamp): void {
    expect((new Chapter('X', $ms))->timestamp())->toBe($timestamp);
})->with([
    [0, '0:00'],
    [9_999, '0:09'],
    [65_000, '1:05'],
    [754_000, '12:34'],
    [3_599_999, '59:59'],
    [3_600_000, '1:00:00'],
    [3_723_000, '1:02:03'],
    [36_000_000, '10:00:00'],
]);

it('builds a 40-minute video with chapters past the hour', function (): void {
    $chapters = ChapterBuilder::build(sceneStarts([['Intro', 0], ['Middle', 1_800], ['Late', 3_650]]), 3_700_000);

    expect(ChapterBuilder::block($chapters))->toBe("0:00 Intro\n30:00 Middle\n1:00:50 Late");
});

describe('description', function (): void {
    beforeEach(function (): void {
        $this->chapters = [new Chapter('Intro', 0), new Chapter('Brake', 30_000), new Chapter('Outro', 61_000)];
    });

    it('appends the chapters after a blank line', function (): void {
        expect(SeoBuilder::appendChapters('About elevators.', $this->chapters))
            ->toBe("About elevators.\n\n0:00 Intro\n0:30 Brake\n1:01 Outro")
            ->and(SeoBuilder::appendChapters('', $this->chapters))->toBe("0:00 Intro\n0:30 Brake\n1:01 Outro")
            ->and(SeoBuilder::appendChapters('About elevators.', []))->toBe('About elevators.');
    });
});

describe('edge cases', function (): void {
    it('keeps the first chapter at 0:00 even when the first scene starts later', function (): void {
        expect(chapterLines(ChapterBuilder::build(sceneStarts([['A', 3], ['B', 30], ['C', 60]]), 90_000)))
            ->toBe(['0:00 A', '0:30 B', '1:00 C']);
    });

    it('merges a chain of short chapters until the rules hold', function (): void {
        $chapters = ChapterBuilder::build(sceneStarts([
            ['A', 0], ['B', 5], ['C', 9], ['D', 14], ['E', 40], ['F', 70],
        ]), 100_000);

        // A (5 s) and then B (9 s) are first and short: each gives way to the next one, which starts at 0:00.
        expect(chapterLines($chapters))->toBe(['0:00 C', '0:14 D', '0:40 E', '1:10 F']);
    });

    it('gives no chapters when every chapter is short', function (): void {
        expect(ChapterBuilder::build(sceneStarts([['A', 0], ['B', 5], ['C', 9], ['D', 14]]), 20_000))->toBe([]);
    });

    it('treats a chapter of 9.999 s as short', function (): void {
        $starts = [
            ['title' => 'A', 'start_ms' => 0],
            ['title' => 'B', 'start_ms' => 20_000],
            ['title' => 'C', 'start_ms' => 29_999],
            ['title' => 'D', 'start_ms' => 50_000],
        ];

        // B lasts 9.999 s: merged into A; C keeps its own start.
        expect(chapterLines(ChapterBuilder::build($starts, 80_000)))->toBe(['0:00 A', '0:29 C', '0:50 D']);
    });

    it('clamps negative starts and joins sections that differ only in whitespace', function (): void {
        $chapters = ChapterBuilder::build([
            ['title' => 'Intro', 'start_ms' => -500],
            ['title' => " Intro\t", 'start_ms' => 10_000],
            ['title' => 'Brake  part', 'start_ms' => 30_000],
            ['title' => 'Brake part', 'start_ms' => 45_000],
            ['title' => 'Outro', 'start_ms' => 60_000],
        ], 90_000);

        expect(chapterLines($chapters))->toBe(['0:00 Intro', '0:30 Brake part', '1:00 Outro']);
    });

    it('gives no chapters for a single section', function (): void {
        expect(ChapterBuilder::build(sceneStarts([['Only', 0], ['Only', 60], ['Only', 120]]), 180_000))->toBe([]);
    });
});

describe('description text', function (): void {
    beforeEach(function (): void {
        $this->old = "0:00 A\n0:10 B\n0:20 C";
        $this->new = "0:00 Intro\n0:30 Brake\n1:01 Outro";
    });

    it('replaces an exact block in place and keeps the owner text', function (): void {
        $text = "My own text.\n\n0:00 A\n0:10 B\n0:20 C\n\nFollow the channel!";

        expect(SeoDescription::replaceBlock($text, $this->old, $this->new))
            ->toBe("My own text.\n\n0:00 Intro\n0:30 Brake\n1:01 Outro\n\nFollow the channel!")
            ->and(SeoDescription::replaceBlock($this->old, $this->old, $this->new))->toBe($this->new);
    });

    it('is idempotent when the block does not change', function (): void {
        $text = "Text.\n\n".$this->old;

        expect(SeoDescription::replaceBlock($text, $this->old, $this->old))->toBe($text);
    });

    it('refuses anything that is not the exact block once, as whole lines', function (string $text): void {
        expect(SeoDescription::replaceBlock($text, $this->old, $this->new))->toBeNull();
    })->with([
        'missing' => ['Just text.'],
        'one line changed' => ["0:00 A\n0:10 Bee\n0:20 C"],
        'line removed' => ["0:00 A\n0:20 C"],
        'extra text at the end of the last line' => ["0:00 A\n0:10 B\n0:20 C and more"],
        'extra text before the first line' => ["See 0:00 A\n0:10 B\n0:20 C"],
        'twice' => ["0:00 A\n0:10 B\n0:20 C\n\n0:00 A\n0:10 B\n0:20 C"],
        'regex characters' => ["0:00 A\n0.10 B\n0:20 C"],
        'invalid UTF-8' => ["\xC3\x28 0:00 A\n0:10 B\n0:20 C"],
    ]);

    it('treats regex metacharacters in titles literally', function (): void {
        $old = "0:00 Why (and how)?\n0:30 1+1=2 [really]\n1:00 $5 /end/";

        expect(SeoDescription::replaceBlock("x\n\n".$old, $old, $this->new))->toBe("x\n\n".$this->new)
            ->and(SeoDescription::replaceBlock("x\n\n0:00 Why and how\n0:30 11=2 really\n1:00 5 end", $old, $this->new))->toBeNull();
    });

    it('removes the block and the blank line that separated it', function (string $text, string $expected): void {
        expect(SeoDescription::replaceBlock($text, $this->old, ''))->toBe($expected);
    })->with([
        'middle' => ["Text.\n\n0:00 A\n0:10 B\n0:20 C\n\nBye", "Text.\n\nBye"],
        'end' => ["Text.\n\n0:00 A\n0:10 B\n0:20 C", 'Text.'],
        'start' => ["0:00 A\n0:10 B\n0:20 C\n\nBye", 'Bye'],
        'alone' => ["0:00 A\n0:10 B\n0:20 C", ''],
        'CRLF' => ["Text.\r\n\r\n0:00 A\r\n0:10 B\r\n0:20 C\r\n\r\nBye", "Text.\r\n\r\nBye"],
    ]);

    it('counts whole-line occurrences', function (): void {
        expect(SeoDescription::occurrences("x\n".$this->old, $this->old))->toBe(1)
            ->and(SeoDescription::occurrences($this->old."\n\n".$this->old, $this->old))->toBe(2)
            ->and(SeoDescription::occurrences('x', ''))->toBe(0);
    });

    it('recognises a chapter list someone else wrote', function (string $text, bool $expected): void {
        expect(SeoDescription::hasChapterList($text))->toBe($expected);
    })->with([
        '0:00 list' => ["About.\n\n0:00 Start\n0:30 Middle\n1:00 End", true],
        '00:00 list' => ["00:00 Start\n00:30 Middle\n01:00 End", true],
        '0:00:00 list' => ["0:00:00 Start\n0:30:00 Middle\n1:00:00 End", true],
        'CRLF list' => ["0:00 Start\r\n0:30 Middle\r\n1:00 End", true],
        'indented' => ["  0:00 Start\n  0:30 Middle\n  1:00 End", true],
        'only two lines' => ["0:00 Start\n0:30 End", false],
        'gap in the list' => ["0:00 Start\n0:30 Middle\n\n1:00 End", false],
        'not starting at 0:00' => ["0:10 Start\n0:30 Middle\n1:00 End", false],
        '0:001 is not 0:00' => ["0:001 Start\n0:30 Middle\n1:00 End", false],
        'timestamps inside sentences' => ["See 0:00 here\nand 0:30 there\nand 1:00", false],
        'plain text' => ['Nothing here.', false],
    ]);
});
