<?php

declare(strict_types=1);

use App\Domain\Captions\CharacterAlignment;
use App\Domain\Captions\InvalidSceneAlignment;
use App\Domain\Captions\SceneAlignmentFile;
use Tests\Support\AlignmentFixtures;

it('reads a version 1 file', function (): void {
    $scene = SceneAlignmentFile::fromJson(AlignmentFixtures::json(
        AlignmentFixtures::file('s001', 'Ever wondered?', section: 'Hook', prefix: '[curious] '),
    ));

    expect($scene->sceneId)->toBe('s001')
        ->and($scene->section)->toBe('Hook')
        ->and($scene->narration)->toBe('Ever wondered?')
        ->and($scene->textSent)->toBe('[curious] Ever wondered?')
        ->and($scene->tagPrefixLength)->toBe(10)
        ->and($scene->durationMs)->toBe(24 * 50)
        ->and($scene->requestId)->toBe('req-s001')
        ->and($scene->alignment)->toBeInstanceOf(CharacterAlignment::class)
        ->and($scene->alignment?->startsMs[10])->toBe(500)
        ->and($scene->alignment?->endsMs[10])->toBe(550)
        ->and($scene->normalizedAlignment)->toBeNull()
        ->and($scene->isEstimated())->toBeFalse();
});

it('uses alignment, then normalized_alignment, then flags the scene as estimated', function (): void {
    $both = AlignmentFixtures::file('s001', 'Hi there');
    $both['normalized_alignment'] = AlignmentFixtures::evenTimings(mb_str_split('Hi there'), 10);
    $scene = SceneAlignmentFile::fromJson(AlignmentFixtures::json($both));
    expect($scene->timingSource())->toBe($scene->alignment);

    $normalizedOnly = SceneAlignmentFile::fromJson(AlignmentFixtures::json(
        AlignmentFixtures::file('s001', 'Hi there', timedAs: 'normalized_alignment'),
    ));
    expect($normalizedOnly->timingSource())->toBe($normalizedOnly->normalizedAlignment)
        ->and($normalizedOnly->isEstimated())->toBeFalse();

    $none = SceneAlignmentFile::fromJson(AlignmentFixtures::json(
        AlignmentFixtures::file('s001', 'Hi there', durationMs: 900, timedAs: null),
    ));
    expect($none->timingSource())->toBeNull()
        ->and($none->isEstimated())->toBeTrue();
});

it('rejects other versions', function (mixed $version): void {
    $file = AlignmentFixtures::file('s001', 'Hi');
    $file['version'] = $version;

    expect(fn () => SceneAlignmentFile::fromJson(AlignmentFixtures::json($file)))
        ->toThrow(InvalidSceneAlignment::class, 'Unsupported alignment file version');
})->with([2, 0, '1', null]);

it('rejects a file without version', function (): void {
    $file = AlignmentFixtures::file('s001', 'Hi');
    unset($file['version']);

    expect(fn () => SceneAlignmentFile::fromJson(AlignmentFixtures::json($file)))
        ->toThrow(InvalidSceneAlignment::class, 'version');
});

it('rejects text that is not a JSON object', function (string $json): void {
    expect(fn () => SceneAlignmentFile::fromJson($json))->toThrow(InvalidSceneAlignment::class, 'not valid JSON');
})->with(['{', '[]', '"text"', '']);

it('rejects fields with the wrong shape', function (Closure $mutate, string $field): void {
    $file = AlignmentFixtures::file('s001', 'Hi there');
    $mutate($file);

    expect(fn () => SceneAlignmentFile::fromJson(AlignmentFixtures::json($file)))
        ->toThrow(InvalidSceneAlignment::class, "\"{$field}\"");
})->with([
    'missing narration' => [function (array &$file): void {
        unset($file['narration']);
    }, 'narration'],
    'empty scene id' => [function (array &$file): void {
        $file['scene_id'] = '';
    }, 'scene_id'],
    'negative duration' => [function (array &$file): void {
        $file['duration_ms'] = -1;
    }, 'duration_ms'],
    'float duration' => [function (array &$file): void {
        $file['duration_ms'] = 12.5;
    }, 'duration_ms'],
    'prefix longer than text' => [function (array &$file): void {
        $file['tag_prefix_length'] = 99;
    }, 'tag_prefix_length'],
    'numeric request id' => [function (array &$file): void {
        $file['request_id'] = 5;
    }, 'request_id'],
    'alignment not an object' => [function (array &$file): void {
        $file['alignment'] = 'x';
    }, 'alignment'],
    'lists of different lengths' => [function (array &$file): void {
        array_pop($file['alignment']['character_end_times_seconds']);
    }, 'alignment'],
    'non-string character' => [function (array &$file): void {
        $file['alignment']['characters'][0] = 1;
    }, 'alignment.characters'],
    'string time' => [function (array &$file): void {
        $file['alignment']['character_start_times_seconds'][0] = '0.5';
    }, 'alignment.character_start_times_seconds'],
]);

it('clamps negative and huge times instead of rejecting them', function (): void {
    $file = AlignmentFixtures::file('s001', 'Hi there');
    $file['alignment']['character_start_times_seconds'][0] = -0.5;
    $file['alignment']['character_end_times_seconds'][0] = 1e300;

    $scene = SceneAlignmentFile::fromJson(AlignmentFixtures::json($file));

    expect($scene->alignment?->startsMs[0])->toBe(0)
        ->and($scene->alignment?->endsMs[0])->toBe(CharacterAlignment::MAX_SECONDS * 1000);
});

it('falls back to normalized_alignment when alignment is empty, and flags no timings at all as estimated', function (): void {
    $empty = ['characters' => [], 'character_start_times_seconds' => [], 'character_end_times_seconds' => []];
    $file = AlignmentFixtures::file('s001', 'Hi there', timedAs: 'normalized_alignment');
    $file['alignment'] = $empty;
    $scene = SceneAlignmentFile::fromJson(AlignmentFixtures::json($file));

    expect($scene->timingSource())->toBe($scene->normalizedAlignment)
        ->and($scene->isEstimated())->toBeFalse();

    $file['normalized_alignment'] = $empty;
    $none = SceneAlignmentFile::fromJson(AlignmentFixtures::json($file));

    expect($none->timingSource())->toBeNull()
        ->and($none->isEstimated())->toBeTrue();
});

it('rejects a non-finite time without throwing anything else', function (): void {
    $json = str_replace('"character_start_times_seconds":[0,', '"character_start_times_seconds":[1e400,', AlignmentFixtures::json(
        AlignmentFixtures::file('s001', 'Hi there'),
    ));

    expect($json)->toContain('1e400')
        ->and(fn () => SceneAlignmentFile::fromJson($json))->toThrow(InvalidSceneAlignment::class);
});

it('gives a pt_BR reason for the panel', function (): void {
    try {
        SceneAlignmentFile::fromJson('{"version": 2}');
    } catch (InvalidSceneAlignment $exception) {
        expect($exception->reason)->toBe('versão «2» não suportada (esperada 1)');

        return;
    }

    $this->fail('No exception thrown.');
});

it('replaces the section', function (): void {
    $scene = SceneAlignmentFile::fromJson(AlignmentFixtures::json(AlignmentFixtures::file('s001', 'Hi', section: 'Old')));

    expect($scene->withSection('New')->section)->toBe('New')
        ->and($scene->withSection('New')->narration)->toBe('Hi')
        ->and($scene->section)->toBe('Old');
});
