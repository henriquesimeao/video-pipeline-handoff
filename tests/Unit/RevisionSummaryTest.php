<?php

declare(strict_types=1);

use App\Filament\Resources\Scripts\Support\RevisionSummary;
use Illuminate\Support\HtmlString;

/**
 * @return array<string, mixed>
 */
function elevatorPayload(): array
{
    /** @var array<string, mixed> */
    return json_decode((string) file_get_contents(__DIR__.'/../../docs/contracts/examples/elevator.v1.json'), true);
}

it('summarizes each scene of the example at 150 words per minute', function (): void {
    $scenes = (new RevisionSummary(elevatorPayload()))->scenes();

    expect(array_column($scenes, 'scene_id'))->toBe(['s001', 's002', 's003', 's004', 's005', 's006'])
        ->and(array_column($scenes, 'words'))->toBe([25, 27, 23, 23, 11, 21])
        ->and(array_column($scenes, 'estimated'))->toBe(['0:10', '0:11', '0:09', '0:09', '0:04', '0:08'])
        ->and(array_column($scenes, 'visual'))->toBe([
            'character', 'template · timeline', 'template · labeled_diagram', 'template · labeled_diagram', 'stock', 'character',
        ])
        ->and(array_column($scenes, 'pose'))->toBe(['pointing', null, 'explaining', 'thinking', null, 'waving'])
        ->and($scenes[0]['section'])->toBe('Intro');
});

it('shows expression codes with their descriptions for a reference character (decision 100)', function (): void {
    $payload = elevatorPayload();
    $payload['scenes'][0]['character'] = ['pose' => 'e1', 'emotion' => 'g1'];
    $payload['scenes'][2]['character'] = ['pose' => 'pointing', 'emotion' => 'E2'];

    $scenes = (new RevisionSummary($payload, expressions: ['E1' => 'Atento', 'E2' => '', 'G1' => 'Aponta']))->scenes();

    expect(array_column($scenes, 'pose'))->toBe(['E1 — Atento', null, 'pointing', 'thinking', null, 'waving'])
        ->and(array_column($scenes, 'emotion'))->toBe(['G1 — Aponta', null, 'E2', 'confident', null, 'happy']);
});

it('shows no pose when the channel has no character', function (): void {
    $scenes = (new RevisionSummary(elevatorPayload(), channelHasCharacter: false))->scenes();

    expect(array_column($scenes, 'pose'))->toBe([null, null, null, null, null, null])
        ->and(array_column($scenes, 'visual'))->toContain('character');
});

it('totals the example: 6 scenes, 130 words, 0:52 against 25:00', function (): void {
    expect((new RevisionSummary(elevatorPayload()))->totals())->toBe([
        'scenes' => 6,
        'words' => 130,
        'estimated' => '0:52',
        'target' => '25:00',
    ]);
});

it('estimates a short from its scenes plus its hook', function (): void {
    expect((new RevisionSummary(elevatorPayload()))->shorts())->toBe([[
        'short_id' => 'sh01',
        'title' => 'The man who cut his own elevator rope',
        'scene_ids' => ['s002', 's003'],
        'words' => 59, // hook 9 + s002 27 + s003 23
        'estimated' => '0:24',
    ]]);
});

it('lists sources and only links http(s) URLs', function (): void {
    $payload = elevatorPayload();
    $payload['sources'][1]['url'] = 'javascript:alert(1)';

    $sources = (new RevisionSummary($payload))->sources();

    expect($sources[0])->toBe([
        'source_id' => 'src01',
        'title' => 'Elisha Otis - Wikipedia',
        'url' => 'https://en.wikipedia.org/wiki/Elisha_Otis',
        'accessed_on' => '2026-12-05',
    ])
        ->and($sources[1]['url'])->toBeNull()
        ->and(RevisionSummary::sourceLink('Elevator', null))->toBe('Elevator');

    $link = RevisionSummary::sourceLink('A <b>title</b>', 'https://example.com/?a=1&b=2');

    expect($link)->toBeInstanceOf(HtmlString::class)
        ->and((string) $link)->toBe('<a href="https://example.com/?a=1&amp;b=2" target="_blank" rel="noopener noreferrer" style="text-decoration: underline">A &lt;b&gt;title&lt;/b&gt;</a>');
});

it('keeps short narrations and expands long ones, escaped', function (): void {
    expect(RevisionSummary::narrationExcerpt('Short line.'))->toBe('Short line.');

    $long = str_repeat('word ', 30).'<script>';
    $excerpt = RevisionSummary::narrationExcerpt($long);

    expect($excerpt)->toBeInstanceOf(HtmlString::class)
        ->and((string) $excerpt)->toStartWith('<details><summary style="cursor: pointer">word word')
        ->and((string) $excerpt)->toContain('…</summary>')
        ->and((string) $excerpt)->toContain('&lt;script&gt;')
        ->and((string) $excerpt)->not->toContain('<script>');
});

it('tolerates a payload without lists', function (): void {
    $summary = new RevisionSummary([]);

    expect($summary->scenes())->toBe([])
        ->and($summary->shorts())->toBe([])
        ->and($summary->sources())->toBe([])
        ->and($summary->totals())->toBe(['scenes' => 0, 'words' => 0, 'estimated' => '0:00', 'target' => null]);
});
