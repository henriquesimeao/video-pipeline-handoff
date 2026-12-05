<?php

declare(strict_types=1);

use App\Enums\Renderer;
use App\Models\Channel;
use App\Models\Character;
use App\Models\Script;
use App\Models\Template;
use App\Models\Voice;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;

it('requires a unique slug', function (): void {
    Channel::factory()->create(['slug' => 'science-daily']);

    expect(fn () => Channel::factory()->create(['slug' => 'science-daily']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('allows a voice on one channel only', function (): void {
    $voice = Voice::factory()->create();
    Channel::factory()->create(['voice_id' => $voice->getKey()]);

    expect(fn () => Channel::factory()->create(['voice_id' => $voice->getKey()]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('casts the renderer, style and budgets', function (): void {
    $style = ['colors' => ['primary' => '#ff0000'], 'fonts' => ['heading' => 'Inter'], 'logo' => null];

    $channel = Channel::factory()->create([
        'default_renderer' => 'remotion',
        'style' => $style,
        'budget_long_usd' => '12.5',
        'budget_short_usd' => 0.75,
    ])->refresh();

    expect($channel->default_renderer)->toBe(Renderer::Remotion)
        ->and($channel->style)->toBeJsonEquivalentTo($style)
        ->and($channel->budget_long_usd)->toBe('12.50')
        ->and($channel->budget_short_usd)->toBe('0.75');
});

it('rejects a renderer outside the enum', function (): void {
    expect(fn () => Channel::factory()->create(['default_renderer' => 'blender']))
        ->toThrow(ValueError::class);
});

it('links voice, character, templates and scripts', function (): void {
    $character = Character::factory()->create();
    $channel = Channel::factory()->withCharacter($character)->create();
    $template = Template::factory()->for($channel)->create();
    $script = Script::factory()->for($channel)->create();

    expect($channel->voice->channel->is($channel))->toBeTrue()
        ->and($channel->character->is($character))->toBeTrue()
        ->and($character->channels->modelKeys())->toBe([$channel->getKey()])
        ->and($channel->templates->modelKeys())->toBe([$template->getKey()])
        ->and($channel->scripts->modelKeys())->toBe([$script->getKey()])
        ->and($template->channel->is($channel))->toBeTrue()
        ->and($script->channel->is($channel))->toBeTrue();
});

it('allows channels without a character', function (): void {
    $channel = Channel::factory()->create();

    expect($channel->character_id)->toBeNull()
        ->and($channel->character)->toBeNull();
});

it('soft deletes channels, voices, characters and templates', function (): void {
    $channel = Channel::factory()->withCharacter()->create();
    $template = Template::factory()->for($channel)->create();

    $template->delete();
    $channel->delete();
    $channel->voice->delete();
    $channel->character->delete();

    expect(Channel::query()->count())->toBe(0)
        ->and(Channel::withTrashed()->count())->toBe(1)
        ->and(Voice::withTrashed()->whereNotNull('deleted_at')->count())->toBe(1)
        ->and(Character::withTrashed()->whereNotNull('deleted_at')->count())->toBe(1)
        ->and(Template::withTrashed()->whereNotNull('deleted_at')->count())->toBe(1);
});

it('restricts hard deletes of a voice used by a channel', function (): void {
    $channel = Channel::factory()->create();

    expect(fn () => $channel->voice->forceDelete())->toThrow(QueryException::class)
        ->and(Voice::query()->whereKey($channel->voice_id)->exists())->toBeTrue();
});

it('round-trips voice settings and character poses as arrays', function (): void {
    $settings = ['stability' => 0.4, 'similarity_boost' => 0.8, 'use_speaker_boost' => false];
    $poses = ['poses' => ['neutral', 'pointing'], 'mouths' => Character::RHUBARB_MOUTHS];

    $voice = Voice::factory()->create(['settings' => $settings])->refresh();
    $character = Character::factory()->create(['poses' => $poses])->refresh();

    expect($voice->settings)->toBeJsonEquivalentTo($settings)
        ->and($voice->provider)->toBe('elevenlabs')
        ->and($character->poses)->toBeJsonEquivalentTo($poses);
});

it('defaults the voice provider to elevenlabs', function (): void {
    $attributes = Voice::factory()->raw();
    unset($attributes['provider']);

    expect(Voice::query()->create($attributes)->refresh()->provider)->toBe('elevenlabs');
});
