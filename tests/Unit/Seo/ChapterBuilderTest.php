<?php

declare(strict_types=1);

use App\Domain\Seo\Chapter;
use App\Domain\Seo\ChapterBuilder;
use App\Domain\Seo\SeoBuilder;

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

    it('replaces only the chapters block of an edited description', function (): void {
        $edited = "My own text.\n\n0:00 Old intro\n0:12 Old part\n0:40 Old end\n\nFollow the channel!";

        expect(SeoBuilder::replaceChapters($edited, $this->chapters))
            ->toBe("My own text.\n\n0:00 Intro\n0:30 Brake\n1:01 Outro\n\nFollow the channel!");
    });

    it('replaces the last block, keeps other timestamps and appends when there is none', function (): void {
        $text = "See 0:00 below.\n1:30 is a fun moment\n\n0:00 A\n0:10 B\n0:20 C";

        expect(SeoBuilder::replaceChapters($text, $this->chapters))
            ->toBe("See 0:00 below.\n1:30 is a fun moment\n\n0:00 Intro\n0:30 Brake\n1:01 Outro")
            ->and(SeoBuilder::replaceChapters('Just text.', $this->chapters))->toBe("Just text.\n\n0:00 Intro\n0:30 Brake\n1:01 Outro");
    });

    it('removes the block when there are no chapters any more', function (): void {
        expect(SeoBuilder::replaceChapters("Text.\r\n\r\n0:00 A\r\n0:10 B\r\n0:20 C\r\n\r\nBye", []))->toBe("Text.\n\nBye");
    });

    it('is idempotent', function (): void {
        $once = SeoBuilder::replaceChapters('Text.', $this->chapters);

        expect(SeoBuilder::replaceChapters($once, $this->chapters))->toBe($once);
    });
});
