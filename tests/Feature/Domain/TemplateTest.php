<?php

declare(strict_types=1);

use App\Models\Channel;
use App\Models\Template;
use Illuminate\Database\UniqueConstraintViolationException;

describe('key uniqueness (decision 34)', function (): void {
    it('rejects two global templates with the same key', function (): void {
        Template::factory()->create(['key' => 'timeline']);

        expect(fn () => Template::factory()->create(['key' => 'timeline']))
            ->toThrow(UniqueConstraintViolationException::class);
    });

    it('rejects two templates with the same key in the same channel', function (): void {
        $channel = Channel::factory()->create();
        Template::factory()->for($channel)->create(['key' => 'timeline']);

        expect(fn () => Template::factory()->for($channel)->create(['key' => 'timeline']))
            ->toThrow(UniqueConstraintViolationException::class);
    });

    it('allows the same key in a channel, in another channel and among globals', function (): void {
        Template::factory()->create(['key' => 'timeline']);
        Template::factory()->for(Channel::factory())->create(['key' => 'timeline']);
        Template::factory()->for(Channel::factory())->create(['key' => 'timeline']);

        expect(Template::query()->where('key', 'timeline')->count())->toBe(3);
    });

    it('keeps the key taken by a soft-deleted global template', function (): void {
        Template::factory()->create(['key' => 'timeline'])->delete();

        expect(fn () => Template::factory()->create(['key' => 'timeline']))
            ->toThrow(UniqueConstraintViolationException::class);
    });
});

describe('resolveFor', function (): void {
    it('returns the channel template when both exist', function (): void {
        $channel = Channel::factory()->create();
        Template::factory()->create(['key' => 'timeline']);
        $own = Template::factory()->for($channel)->create(['key' => 'timeline']);

        expect(Template::resolveFor($channel, 'timeline')?->is($own))->toBeTrue();
    });

    it('returns the global template when the channel has none', function (): void {
        $channel = Channel::factory()->create();
        $global = Template::factory()->create(['key' => 'timeline']);
        Template::factory()->for(Channel::factory())->create(['key' => 'timeline']);

        expect(Template::resolveFor($channel, 'timeline')?->is($global))->toBeTrue();
    });

    it('returns null when no template has the key', function (): void {
        $channel = Channel::factory()->create();
        Template::factory()->create(['key' => 'timeline']);
        Template::factory()->for(Channel::factory())->create(['key' => 'labeled_diagram']);

        expect(Template::resolveFor($channel, 'labeled_diagram'))->toBeNull();
    });

    it('ignores soft-deleted templates', function (): void {
        $channel = Channel::factory()->create();
        $global = Template::factory()->create(['key' => 'timeline']);
        Template::factory()->for($channel)->create(['key' => 'timeline'])->delete();

        expect(Template::resolveFor($channel, 'timeline')?->is($global))->toBeTrue();

        $global->delete();

        expect(Template::resolveFor($channel, 'timeline'))->toBeNull();
    });
});

it('round-trips params_schema as an array', function (): void {
    $schema = [
        '$schema' => 'https://json-schema.org/draft/2020-12/schema',
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['year'],
        'properties' => ['year' => ['type' => 'string', 'maxLength' => 20]],
    ];

    $template = Template::factory()->create(['params_schema' => $schema])->refresh();

    expect($template->params_schema)->toBeJsonEquivalentTo($schema)
        ->and($template->toArray())->not->toHaveKey('global_key');
});
