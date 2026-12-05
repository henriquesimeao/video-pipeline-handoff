<?php

declare(strict_types=1);

use App\Domain\Seo\SeoLimits;
use App\Domain\Seo\SeoWarning;

it('counts the description in UTF-8 bytes', function (): void {
    expect(SeoLimits::warnings('t', str_repeat('a', 5_000), []))->toBe([])
        ->and(SeoLimits::warnings('t', str_repeat('a', 5_001), []))->toBe([SeoWarning::DESCRIPTION_TOO_LONG])
        // 2 500 characters, 5 000 bytes: still fine; one more accented letter is over.
        ->and(SeoLimits::warnings('t', str_repeat('é', 2_500), []))->toBe([])
        ->and(SeoLimits::warnings('t', str_repeat('é', 2_501), []))->toBe([SeoWarning::DESCRIPTION_TOO_LONG]);
});

it('counts the title in characters', function (): void {
    expect(SeoLimits::warnings(str_repeat('é', 100), '', []))->toBe([])
        ->and(SeoLimits::warnings(str_repeat('a', 101), '', []))->toBe([SeoWarning::TITLE_TOO_LONG]);
});

it('counts tags as YouTube does: quotes around tags with spaces and commas between tags', function (array $tags, int $length): void {
    expect(SeoLimits::tagsLength($tags))->toBe($length);
})->with([
    'none' => [[], 0],
    'one' => [['elevator'], 8],
    'two' => [['elevator', 'physics'], 8 + 1 + 7],
    'with a space' => [['how elevators work'], 18 + 2],
    'multibyte' => [['física'], 6],
]);

it('warns when the tags pass 500 characters, and not at 500', function (): void {
    // 50 tags of 9 characters + 49 commas = 499; then one more character.
    $tags = array_fill(0, 50, 'abcdefghi');

    expect(SeoLimits::warnings('t', '', $tags))->toBe([])
        ->and(SeoLimits::warnings('t', '', [...array_slice($tags, 0, 49), 'abcdefghij']))->toBe([])
        ->and(SeoLimits::warnings('t', '', [...array_slice($tags, 0, 49), 'abcdefghijk']))->toBe([SeoWarning::TAGS_TOO_LONG])
        ->and(SeoLimits::warnings('t', '', [...array_slice($tags, 0, 49), 'abcd fghi']))->toBe([SeoWarning::TAGS_TOO_LONG]);
});

it('warns about < and > in the title and the description', function (): void {
    expect(SeoLimits::warnings('a < b', '', []))->toBe([SeoWarning::TITLE_ANGLE_BRACKETS])
        ->and(SeoLimits::warnings('ok', 'x>y', []))->toBe([SeoWarning::DESCRIPTION_ANGLE_BRACKETS])
        ->and(SeoLimits::warnings('ok', '« quotes » and → arrows', []))->toBe([]);
});

it('has a pt_BR message for every warning code', function (string $code): void {
    expect(SeoWarning::message($code))->not->toBe($code);
})->with([
    SeoWarning::CHAPTERS_OUT_OF_DATE,
    SeoWarning::DESCRIPTION_HAS_CHAPTERS,
    SeoWarning::DESCRIPTION_TOO_LONG,
    SeoWarning::TITLE_TOO_LONG,
    SeoWarning::TAGS_TOO_LONG,
    SeoWarning::TITLE_ANGLE_BRACKETS,
    SeoWarning::DESCRIPTION_ANGLE_BRACKETS,
]);
