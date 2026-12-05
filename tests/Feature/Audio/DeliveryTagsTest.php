<?php

declare(strict_types=1);

use App\Domain\Audio\DeliveryTags;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
});

/**
 * Scenes of the contract example (`scene_id` => [narration, delivery]).
 *
 * @return array<string, array{0: string, 1: ?string}>
 */
function exampleDeliveries(): array
{
    $script = json_decode((string) file_get_contents(base_path('docs/contracts/examples/elevator.v1.json')), true);

    $scenes = [];
    foreach ($script['scenes'] as $scene) {
        $scenes[$scene['scene_id']] = [$scene['narration'], $scene['delivery'] ?? null];
    }

    return $scenes;
}

it('prefixes the example delivery as an audio tag when the model supports tags', function (): void {
    [$narration, $delivery] = exampleDeliveries()['s001'];

    expect($delivery)->toBe('curious, slightly playful')
        ->and(DeliveryTags::apply($narration, $delivery, true))->toBe("[curious, slightly playful] {$narration}");
});

it('ignores the delivery when the model has no audio tags', function (): void {
    [$narration, $delivery] = exampleDeliveries()['s001'];

    expect(DeliveryTags::apply($narration, $delivery, false))->toBe($narration);
});

it('leaves scenes without delivery unchanged', function (?string $delivery): void {
    expect(DeliveryTags::apply('Hello there.', $delivery, true))->toBe('Hello there.');
})->with([
    'null' => [null],
    'empty' => [''],
    'blank' => ["  \t "],
    'only brackets' => ['[ ]'],
]);

it('cleans the tag: no brackets, no control characters, single spaces', function (): void {
    expect(DeliveryTags::apply('Hi.', "[sad]\n\tand   slow\x07", true))->toBe('[sad and slow] Hi.');
});

it('cuts the tag at 200 characters', function (): void {
    $text = DeliveryTags::apply('Hi.', str_repeat('é', 250), true);

    expect($text)->toBe('['.str_repeat('é', 200).'] Hi.');
});

it('strips tags from a text', function (string $text, string $expected): void {
    expect(DeliveryTags::strip($text))->toBe($expected);
})->with([
    'leading tag' => ['[curious] Hello there.', 'Hello there.'],
    'tag in the middle' => ['Hello [laughs] world.', 'Hello world.'],
    'tag before punctuation' => ['Hello [laughs].', 'Hello.'],
    'consecutive tags' => ['Wait [pause] [whispers] what?', 'Wait what?'],
    'no tag' => ['Plain narration, no tags.', 'Plain narration, no tags.'],
]);

it('gives back the plain narration of every example scene after apply + strip', function (): void {
    foreach (exampleDeliveries() as [$narration, $delivery]) {
        expect(DeliveryTags::strip(DeliveryTags::apply($narration, $delivery, true)))->toBe($narration);
    }
});
