<?php

declare(strict_types=1);

use App\Domain\Channels\ChannelAudioStyle;
use App\Models\Channel;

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
        ->and($style->pauseSectionChangeMs)->toBe(700)
        ->and($style->burnCaptionsLong)->toBeFalse();
});

it('uses the defaults for an empty style', function (): void {
    $style = Channel::factory()->create(['style' => []])->refresh()->audioStyle();

    expect($style)->toEqual(new ChannelAudioStyle(300, 700, false));
});

it('reads valid values', function (): void {
    $style = channelWithAudioStyle([
        'pause_between_scenes_ms' => 250,
        'pause_section_change_ms' => 1200,
        'burn_captions_long' => true,
    ])->audioStyle();

    expect($style)->toEqual(new ChannelAudioStyle(250, 1200, true));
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
        'burn_captions_long' => $invalid,
    ])->audioStyle();

    expect($style)->toEqual(new ChannelAudioStyle(300, 700, false));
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
        'burn_captions_long' => true,
    ])->audioStyle();

    expect($style)->toEqual(new ChannelAudioStyle(300, 700, true));
});

it('keeps the valid values when others are invalid', function (): void {
    $style = channelWithAudioStyle([
        'pause_between_scenes_ms' => 'x',
        'pause_section_change_ms' => 900,
        'burn_captions_long' => 'yes',
    ])->audioStyle();

    expect($style)->toEqual(new ChannelAudioStyle(300, 900, false));
});

it('uses the defaults when audio is not an object', function (mixed $audio): void {
    expect(channelWithAudioStyle($audio)->audioStyle())->toEqual(new ChannelAudioStyle(300, 700, false));
})->with([
    'string' => ['fast'],
    'number' => [5],
]);
