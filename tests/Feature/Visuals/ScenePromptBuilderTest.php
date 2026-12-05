<?php

declare(strict_types=1);

use App\Domain\Visuals\ScenePromptBuilder;
use App\Enums\VideoKind;
use App\Models\Channel;

/**
 * @param  array<string, mixed>  $visual
 * @return array<string, mixed>
 */
function sceneWith(array $visual, string $sceneId = 's010'): array
{
    return ['scene_id' => $sceneId, 'section' => 'Intro', 'narration' => 'Hello.', 'visual' => $visual];
}

it('builds the ai_image prompt with the default illustration style and the fixed suffix', function (): void {
    $prompt = ScenePromptBuilder::for(sceneWith(['type' => 'ai_image', 'prompt' => 'A cross-section of a brake.']), Channel::factory()->create());

    expect($prompt)->not->toBeNull()
        ->and($prompt->sceneId)->toBe('s010')
        ->and($prompt->sourceType)->toBe('ai_image')
        ->and($prompt->basePrompt)->toBe('A cross-section of a brake.')
        ->and($prompt->text)->toBe('A cross-section of a brake. Style: clean editorial illustration, soft light. no text, no letters, no logos, no watermark')
        ->and($prompt->aspectRatio)->toBe('16:9')
        ->and($prompt->size)->toBe('1K')
        ->and($prompt->model)->toBe('gemini-nano-banana-2.1')
        ->and($prompt->skus())->toBe([
            'output_image' => 'gemini-nano-banana-2.1-output-image',
            'output_text' => 'gemini-nano-banana-2.1-output-text',
            'input' => 'gemini-nano-banana-2.1-input',
        ]);
});

it('builds ai_video like ai_image (an animated image in the MVP, decision 77)', function (): void {
    $prompt = ScenePromptBuilder::for(sceneWith(['type' => 'ai_video', 'prompt' => 'A counterweight sliding down']), Channel::factory()->create());

    expect($prompt->sourceType)->toBe('ai_video')
        ->and($prompt->text)->toBe('A counterweight sliding down. Style: clean editorial illustration, soft light. no text, no letters, no logos, no watermark');
});

it('turns a stock query into a photograph prompt with the photo style (decision 76)', function (): void {
    $prompt = ScenePromptBuilder::for(sceneWith(['type' => 'stock', 'query' => 'elevator shaft cables machinery']), Channel::factory()->create());

    expect($prompt->sourceType)->toBe('stock')
        ->and($prompt->basePrompt)->toBe('elevator shaft cables machinery')
        ->and($prompt->text)->toBe('Photograph: elevator shaft cables machinery. Style: realistic documentary photograph. no text, no letters, no logos, no watermark');
});

it('uses the channel styles from style.visual', function (): void {
    $channel = Channel::factory()->create(['style' => [
        'colors' => ['primary' => '#000'],
        'visual' => ['image_style' => "flat vector art,\n pastel colors", 'photo_style' => 'moody film photo, 35mm'],
    ]]);

    expect(ScenePromptBuilder::for(sceneWith(['type' => 'ai_image', 'prompt' => 'A brake']), $channel)->text)
        ->toBe('A brake. Style: flat vector art, pastel colors. no text, no letters, no logos, no watermark')
        ->and(ScenePromptBuilder::for(sceneWith(['type' => 'stock', 'query' => 'cables']), $channel)->text)
        ->toBe('Photograph: cables. Style: moody film photo, 35mm. no text, no letters, no logos, no watermark');
});

it('falls back to the defaults for empty or non-string channel styles', function (mixed $style): void {
    $channel = Channel::factory()->create(['style' => ['visual' => ['image_style' => $style, 'photo_style' => $style]]]);

    expect(ScenePromptBuilder::for(sceneWith(['type' => 'ai_image', 'prompt' => 'A brake']), $channel)->text)
        ->toContain('Style: clean editorial illustration, soft light.')
        ->and(ScenePromptBuilder::for(sceneWith(['type' => 'stock', 'query' => 'cables']), $channel)->text)
        ->toContain('Style: realistic documentary photograph.');
})->with([['   '], [42], [null], [['nested']]]);

it('cuts a very long channel style', function (): void {
    $channel = Channel::factory()->create(['style' => ['visual' => ['image_style' => str_repeat('a', 900)]]]);

    $text = ScenePromptBuilder::for(sceneWith(['type' => 'ai_image', 'prompt' => 'A brake']), $channel)->text;

    expect($text)->toBe('A brake. Style: '.str_repeat('a', 500).'. no text, no letters, no logos, no watermark');
});

it('uses 9:16 for shorts', function (): void {
    $prompt = ScenePromptBuilder::for(sceneWith(['type' => 'ai_image', 'prompt' => 'A brake']), Channel::factory()->create(), VideoKind::Short);

    expect($prompt->aspectRatio)->toBe('9:16');
});

it('gives no image to template and character scenes, nor to an empty prompt', function (array $scene): void {
    expect(ScenePromptBuilder::for($scene, Channel::factory()->create()))->toBeNull();
})->with([
    'template' => [sceneWith(['type' => 'template', 'template' => 'timeline', 'params' => ['year' => '1850s', 'label' => 'x']])],
    'character' => [sceneWith(['type' => 'character'])],
    'empty prompt' => [sceneWith(['type' => 'ai_image', 'prompt' => " \n "])],
    'stock without query' => [sceneWith(['type' => 'stock'])],
    'no visual' => [['scene_id' => 's010', 'narration' => 'Hi.']],
    'no scene id' => [['visual' => ['type' => 'ai_image', 'prompt' => 'A brake']]],
]);

it('changes the input hash with the prompt, aspect ratio and scene, not otherwise', function (): void {
    $channel = Channel::factory()->create();
    $base = ScenePromptBuilder::for(sceneWith(['type' => 'ai_image', 'prompt' => 'A brake']), $channel);

    expect(ScenePromptBuilder::for(sceneWith(['type' => 'ai_image', 'prompt' => 'A brake']), $channel)->inputHash())->toBe($base->inputHash())
        ->and($base->inputHash())->toMatch('/^[0-9a-f]{64}$/')
        ->and(ScenePromptBuilder::for(sceneWith(['type' => 'ai_image', 'prompt' => 'A brakes']), $channel)->inputHash())->not->toBe($base->inputHash())
        ->and(ScenePromptBuilder::for(sceneWith(['type' => 'ai_image', 'prompt' => 'A brake']), $channel, VideoKind::Short)->inputHash())->not->toBe($base->inputHash())
        ->and(ScenePromptBuilder::for(sceneWith(['type' => 'ai_image', 'prompt' => 'A brake'], 's011'), $channel)->inputHash())->not->toBe($base->inputHash());

    config()->set('pipeline.visuals.image_size', '2K');
    $large = ScenePromptBuilder::for(sceneWith(['type' => 'ai_image', 'prompt' => 'A brake']), $channel);

    expect($large->inputHash())->not->toBe($base->inputHash())
        ->and($large->size)->toBe('2K');
});

it('changes the input hash with the channel, even with the same prompt text (decision 84)', function (): void {
    $scene = sceneWith(['type' => 'ai_image', 'prompt' => 'A brake']);
    $first = ScenePromptBuilder::for($scene, $channel = Channel::factory()->create());
    $second = ScenePromptBuilder::for($scene, Channel::factory()->create());

    expect($first->channelId)->toBe($channel->getKey())
        ->and($second->text)->toBe($first->text)
        ->and($second->inputHash())->not->toBe($first->inputHash());
});

it('tells which scenes need an image, whatever their prompt', function (array $scene, bool $needs): void {
    expect(ScenePromptBuilder::needsImage($scene))->toBe($needs);
})->with([
    'ai_image with empty prompt' => [sceneWith(['type' => 'ai_image', 'prompt' => ' ']), true],
    'stock without query' => [sceneWith(['type' => 'stock']), true],
    'ai_video' => [sceneWith(['type' => 'ai_video', 'prompt' => 'x']), true],
    'template' => [sceneWith(['type' => 'template', 'template' => 'timeline']), false],
    'no scene id' => [['visual' => ['type' => 'ai_image', 'prompt' => 'A brake']], false],
]);

it('keeps the hash without a thinking level and changes it when one is set', function (): void {
    $channel = Channel::factory()->create();
    $before = ScenePromptBuilder::for(sceneWith(['type' => 'ai_image', 'prompt' => 'A brake']), $channel)->inputHash();

    config()->set('pipeline.visuals.thinking_level', 'minimal');

    expect(ScenePromptBuilder::for(sceneWith(['type' => 'ai_image', 'prompt' => 'A brake']), $channel)->inputHash())->not->toBe($before);
});
