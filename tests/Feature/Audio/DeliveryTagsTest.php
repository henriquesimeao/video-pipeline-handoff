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

it('trims the tag again after the 200-character cut', function (): void {
    expect(DeliveryTags::prefix(str_repeat('a', 199).' b', true))->toBe('['.str_repeat('a', 199).'] ');
});

it('removes format characters (zero-width, bidi marks, BOM) without leaving a space', function (): void {
    expect(DeliveryTags::prefix("ca\u{200B}lm\u{200D} \u{202E}slow\u{FEFF}\u{2066}", true))->toBe('[calm slow] ');
});

it('removes full-width and other square-bracket characters', function (string $delivery): void {
    expect(DeliveryTags::prefix($delivery, true))->toBe('[sad and slow] ');
})->with([
    'full-width' => ['［sad］and slow'],
    'lenticular' => ['【sad】and slow'],
    'tortoise shell' => ['〔sad〕and slow'],
    'white lenticular and tortoise' => ['〖sad〗〘and〙〚slow〛'],
    'math white square' => ['⟦sad⟧ and ⁅slow⁆'],
    'small tortoise' => ['﹝sad﹞and slow'],
]);

it('gives an empty prefix when nothing is left after cleaning', function (string $delivery): void {
    expect(DeliveryTags::prefix($delivery, true))->toBe('')
        ->and(DeliveryTags::apply('Hi.', $delivery, true))->toBe('Hi.');
})->with([
    'control characters' => ["\x00\x07\n\t"],
    'format characters' => ["\u{200B}\u{FEFF}"],
    'brackets only' => ['［】[]'],
]);

it('gives an empty prefix when the model has no tags', function (): void {
    expect(DeliveryTags::prefix('calm', false))->toBe('');
});

it('keeps legitimate brackets of the narration after the prefix', function (): void {
    $text = DeliveryTags::apply('It was patented in [1854].', 'serious', true);
    $prefixLength = mb_strlen(DeliveryTags::prefix('serious', true));

    expect($text)->toBe('[serious] It was patented in [1854].')
        ->and(mb_substr($text, $prefixLength))->toBe('It was patented in [1854].');
});

it('gives back the plain narration of every example scene by cutting the prefix length', function (): void {
    foreach (exampleDeliveries() as [$narration, $delivery]) {
        $prefix = DeliveryTags::prefix($delivery, true);

        expect(mb_substr(DeliveryTags::apply($narration, $delivery, true), mb_strlen($prefix)))->toBe($narration);
    }
});
