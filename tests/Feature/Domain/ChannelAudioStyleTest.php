<?php

declare(strict_types=1);

use App\Domain\Channels\ChannelAudioStyle;
use App\Models\Channel;
use Illuminate\Support\Facades\DB;

/**
 * Channel stored with `style.audio` = `$audio` (omitted when null), read back from the database.
 */
function channelWithAudioStyle(mixed $audio): Channel
{
    $style = ['colors' => ['primary' => '#1e40af']];

    if ($audio !== null) {
        $style['audio'] = $audio;
    }

    return Channel::factory()->create(['style' => $style])->refresh();
}

it('uses the defaults when style has no audio settings', function (): void {
    $style = channelWithAudioStyle(null)->audioStyle();

    expect($style)->toBeInstanceOf(ChannelAudioStyle::class)
        ->and($style->pauseBetweenScenesMs)->toBe(300)
        ->and($style->pauseSectionChangeMs)->toBe(700);
});

it('uses the defaults for an empty style', function (): void {
    $style = Channel::factory()->create(['style' => []])->refresh()->audioStyle();

    expect($style)->toEqual(new ChannelAudioStyle(300, 700));
});

it('reads valid values', function (): void {
    $style = channelWithAudioStyle([
        'pause_between_scenes_ms' => 250,
        'pause_section_change_ms' => 1200,
    ])->audioStyle();

    expect($style)->toEqual(new ChannelAudioStyle(250, 1200));
});

it('ignores an old burn_captions_long key (decision 82)', function (): void {
    $style = channelWithAudioStyle([
        'pause_between_scenes_ms' => 250,
        'pause_section_change_ms' => 1200,
        'burn_captions_long' => true,
    ])->audioStyle();

    expect($style)->toEqual(new ChannelAudioStyle(250, 1200))
        ->and(property_exists($style, 'burnCaptionsLong'))->toBeFalse();
});

it('accepts the bounds 0 and 5000 ms', function (): void {
    $style = channelWithAudioStyle(['pause_between_scenes_ms' => 0, 'pause_section_change_ms' => 5000])->audioStyle();

    expect($style->pauseBetweenScenesMs)->toBe(0)
        ->and($style->pauseSectionChangeMs)->toBe(5000);
});

it('falls back to the default for each invalid value', function (mixed $invalid): void {
    $style = channelWithAudioStyle([
        'pause_between_scenes_ms' => $invalid,
        'pause_section_change_ms' => $invalid,
    ])->audioStyle();

    expect($style)->toEqual(new ChannelAudioStyle(300, 700));
})->with([
    'negative' => [-1],
    'above 5000' => [5001],
    'numeric string' => ['300'],
    'fractional' => [300.5],
    'null' => [null],
    'list' => [[300]],
]);

it('treats a boolean pause as invalid', function (): void {
    $style = channelWithAudioStyle([
        'pause_between_scenes_ms' => true,
        'pause_section_change_ms' => false,
    ])->audioStyle();

    expect($style)->toEqual(new ChannelAudioStyle(300, 700));
});

it('keeps the valid values when others are invalid', function (): void {
    $style = channelWithAudioStyle([
        'pause_between_scenes_ms' => 'x',
        'pause_section_change_ms' => 900,
    ])->audioStyle();

    expect($style)->toEqual(new ChannelAudioStyle(300, 900));
});

it('uses the defaults when audio is not an object', function (mixed $audio): void {
    expect(channelWithAudioStyle($audio)->audioStyle())->toEqual(new ChannelAudioStyle(300, 700));
})->with([
    'string' => ['fast'],
    'number' => [5],
]);

it('accepts floats with an integral value (decision 45)', function (): void {
    expect(ChannelAudioStyle::fromArray([
        'pause_between_scenes_ms' => 900.0,
        'pause_section_change_ms' => 5000.0,
    ]))->toEqual(new ChannelAudioStyle(900, 5000))
        ->and(ChannelAudioStyle::fromArray(['pause_between_scenes_ms' => -0.0])->pauseBetweenScenesMs)->toBe(0);
});

it('reads an integral float stored as such in the JSON column', function (): void {
    $channel = Channel::factory()->create();
    // MySQL keeps 900.0 as a double, so the cast decodes it as a float.
    DB::table('channels')->where('id', $channel->getKey())
        ->update(['style' => '{"audio": {"pause_between_scenes_ms": 900.0, "pause_section_change_ms": 1200.0}}']);

    $audio = $channel->refresh()->style['audio'] ?? null;

    expect($audio['pause_between_scenes_ms'] ?? null)->toBeFloat()
        ->and($channel->audioStyle())->toEqual(new ChannelAudioStyle(900, 1200));
});

it('still rejects floats that are fractional, out of range or not finite', function (float $invalid): void {
    expect(ChannelAudioStyle::fromArray(['pause_between_scenes_ms' => $invalid])->pauseBetweenScenesMs)->toBe(300);
})->with([
    'fractional' => [900.5],
    'negative' => [-1.0],
    'above 5000' => [5001.0],
    'huge' => [1e300],
    'infinite' => [INF],
    'not a number' => [NAN],
]);
