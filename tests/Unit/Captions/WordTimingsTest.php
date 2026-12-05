<?php

declare(strict_types=1);

use App\Domain\Captions\SceneAlignmentFile;
use App\Domain\Captions\Word;
use App\Domain\Captions\WordTimings;
use Tests\Support\AlignmentFixtures;

/**
 * @param  array<string, mixed>  $file
 */
function sceneFrom(array $file): SceneAlignmentFile
{
    return SceneAlignmentFile::fromJson(AlignmentFixtures::json($file));
}

/**
 * @param  list<Word>  $words
 * @return list<array{string, int, int}>
 */
function wordRows(array $words): array
{
    return array_map(static fn (Word $word): array => [$word->text, $word->startMs, $word->endMs], $words);
}

it('skips the tag prefix and keeps brackets of the narration', function (): void {
    // "[curious] " is 10 characters: the narration starts at 10 × 50 ms.
    $words = WordTimings::fromScene(sceneFrom(AlignmentFixtures::file(
        's001',
        'Built in [1854] by Otis.',
        prefix: '[curious] ',
    )));

    expect(wordRows($words))->toBe([
        ['Built', 500, 750],
        ['in', 800, 900],
        ['[1854]', 950, 1250],
        ['by', 1300, 1400],
        ['Otis.', 1450, 1700],
    ])->and($words[0]->sceneId)->toBe('s001')
        ->and($words[0]->estimated)->toBeFalse();
});

it('keeps punctuation attached to the words', function (): void {
    $words = WordTimings::fromScene(sceneFrom(AlignmentFixtures::file('s001', 'The elevator, of course, "never" falls!')));

    expect(array_column(wordRows($words), 0))->toBe(['The', 'elevator,', 'of', 'course,', '"never"', 'falls!']);
});

it('keeps numbers as written', function (): void {
    $words = WordTimings::fromScene(sceneFrom(AlignmentFixtures::file('s002', 'In 1854, Otis cut 2 ropes.')));

    expect(array_column(wordRows($words), 0))->toBe(['In', '1854,', 'Otis', 'cut', '2', 'ropes.']);
});

it('maps the narration onto a timing list without the tag prefix', function (): void {
    $file = AlignmentFixtures::file('s001', 'Hi there', prefix: '[calm] ');
    $file['alignment'] = AlignmentFixtures::evenTimings(mb_str_split('Hi there'));

    $words = WordTimings::fromScene(sceneFrom($file));

    expect(wordRows($words))->toBe([['Hi', 0, 100], ['there', 150, 400]])
        ->and($words[0]->estimated)->toBeFalse();
});

it('falls back to normalized_alignment, by relative position, as estimated', function (): void {
    $file = AlignmentFixtures::file('s002', 'In 1854, Otis', durationMs: 5_000, timedAs: null);
    $normalized = 'In eighteen fifty-four, Otis';
    $file['normalized_alignment'] = AlignmentFixtures::evenTimings(mb_str_split($normalized), 100);

    $words = WordTimings::fromScene(sceneFrom($file));

    // 13 narration characters over 28 timed ones: character i takes timed character ⌊i × 28 / 13⌋.
    expect(wordRows($words))->toBe([
        ['In', 0, 300],     // chars 0–1 → timed 0–2
        ['1854,', 600, 1600], // chars 3–7 → timed 6–15
        ['Otis', 1900, 2600], // chars 9–12 → timed 19–25
    ])->and(array_unique(array_map(fn (Word $word): bool => $word->estimated, $words)))->toBe([true]);
});

it('spreads the words over the duration when there are no timings', function (): void {
    $words = WordTimings::fromScene(sceneFrom(AlignmentFixtures::file('s003', 'aa bbbb', durationMs: 1_200, timedAs: null)));

    expect(wordRows($words))->toBe([['aa', 0, 400], ['bbbb', 400, 1200]])
        ->and($words[0]->estimated)->toBeTrue()
        ->and($words[1]->estimated)->toBeTrue();
});

it('clamps zero-length, inverted and overlapping times', function (): void {
    $file = AlignmentFixtures::file('s001', 'ab cd ef', durationMs: 1_000);
    $file['alignment'] = [
        'characters' => mb_str_split('ab cd ef'),
        // "ab" ends before it starts; "cd" starts before "ab" ends; "ef" ends after the scene.
        'character_start_times_seconds' => [0.5, 0.5, 0.6, 0.4, 0.45, 0.5, 0.9, 0.95],
        'character_end_times_seconds' => [0.3, 0.3, 0.65, 0.45, 0.45, 0.55, 0.95, 1.4],
    ];

    $words = WordTimings::fromScene(sceneFrom($file));

    expect(wordRows($words))->toBe([['ab', 500, 500], ['cd', 500, 500], ['ef', 900, 1000]]);

    foreach ($words as $index => $word) {
        expect($word->endMs)->toBeGreaterThanOrEqual($word->startMs);

        if ($index > 0) {
            expect($word->startMs)->toBeGreaterThanOrEqual($words[$index - 1]->endMs);
        }
    }
});

it('rebuilds the narration with single spaces', function (string $narration, string $normalized, ?string $timedAs): void {
    $words = WordTimings::fromScene(sceneFrom(AlignmentFixtures::file('s001', $narration, prefix: '[warm] ', timedAs: $timedAs)));

    expect(implode(' ', array_column(wordRows($words), 0)))->toBe($normalized);
})->with([
    'spaces and newline' => ["  Ever  wondered\nwhy?\t It  works. ", 'Ever wondered why? It works.', 'alignment'],
    'non-breaking space and accents' => ["Elevadores\u{00A0}não  caem.", 'Elevadores não caem.', 'alignment'],
    'no timings' => ["One  two\n three", 'One two three', null],
    'normalized only' => ['Built in 1854.', 'Built in 1854.', 'normalized_alignment'],
]);

it('returns no words for a blank narration', function (): void {
    expect(WordTimings::fromScene(sceneFrom(AlignmentFixtures::file('s001', '   '))))->toBe([]);
});
