<?php

declare(strict_types=1);

use App\Domain\Visuals\Gemini\Video\VideoCost;
use App\Domain\Visuals\Gemini\Video\VideoUsage;
use App\Exceptions\MissingPriceException;
use App\Models\ProviderPrice;
use Carbon\CarbonImmutable;
use Database\Seeders\ProviderPriceSeeder;
use Tests\Support\OmniFakes;

it('estimates duration × tokens per second of the resolution, plus the prompt and each reference image', function (string $resolution, int $videoTokens, string $total): void {
    OmniFakes::prices();

    $usage = VideoUsage::estimate(8, $resolution, 2);

    expect($usage->videoOutputTokens)->toBe($videoTokens)
        ->and($usage->inputTokens)->toBe(100 + 2 * 1120)
        ->and($usage->textOutputTokens)->toBe(0)
        ->and($usage->estimated)->toBeTrue()
        ->and(app(VideoCost::class)->costOf(OmniFakes::MODEL, $usage))->toBe($total);
})->with([
    // 15448 × 12/1M = 0.1854; 2340 × 1.5/1M = 0.0035
    '360p' => ['360p', 8 * 1931, '0.1889'],
    // 46336 × 12/1M = 0.5560
    '720p' => ['720p', 8 * 5792, '0.5595'],
    // 69504 × 12/1M = 0.8340
    '1080p' => ['1080p', 8 * 8688, '0.8375'],
]);

it('reads the tokens per second and the input estimate from the config', function (): void {
    config()->set('pipeline.character.omni_video_tokens_per_second', ['720p' => 6000]);
    config()->set('pipeline.character.omni_estimated_input_tokens', 50);
    config()->set('pipeline.character.omni_estimated_tokens_per_reference_image', 258);

    $usage = VideoUsage::estimate(5, '720p', 3);

    expect($usage->videoOutputTokens)->toBe(30000)
        ->and($usage->inputTokens)->toBe(50 + 3 * 258)
        ->and(VideoUsage::videoTokensFor(5, '1080p'))->toBe(5 * 8688);
});

it('prices each part with its sku and skips parts without tokens', function (): void {
    OmniFakes::prices();
    $usage = new VideoUsage(inputTokens: 2600, videoOutputTokens: 46336, textOutputTokens: 300, thoughtTokens: 300, estimated: false);

    expect(app(VideoCost::class)->breakdown(OmniFakes::MODEL, $usage))->toBe([
        ['part' => 'output_video', 'sku' => 'gemini-omni-1.2-flash-output-video', 'tokens' => 46336, 'cost_usd' => '0.5560'],
        ['part' => 'output_text', 'sku' => 'gemini-omni-1.2-flash-output-text', 'tokens' => 300, 'cost_usd' => '0.0027'],
        ['part' => 'input', 'sku' => 'gemini-omni-1.2-flash-input', 'tokens' => 2600, 'cost_usd' => '0.0039'],
    ])->and(app(VideoCost::class)->costOf(OmniFakes::MODEL, $usage))->toBe('0.5626')
        ->and(app(VideoCost::class)->breakdown(OmniFakes::MODEL, new VideoUsage(10, 0, 0, 0, false)))->toHaveCount(1);
});

it('needs the prices in force', function (): void {
    app(VideoCost::class)->costOf(OmniFakes::MODEL, VideoUsage::estimate(8, '720p', 0));
})->throws(MissingPriceException::class);

it('parses the usage of a response', function (array $usage, int $videos, array $expected): void {
    $parsed = VideoUsage::fromResponse($usage, 8, '720p', 2, $videos);

    expect($parsed)->not->toBeNull()
        ->and([$parsed->inputTokens, $parsed->videoOutputTokens, $parsed->textOutputTokens, $parsed->thoughtTokens, $parsed->estimated])->toBe($expected);
})->with([
    'by modality, thought separate' => [OmniFakes::usage(input: 2600, video: 46336, text: 20, thought: 300), 1, [2600, 46336, 320, 300, false]],
    'audio counts as video' => [[
        'total_input_tokens' => 10,
        'total_output_tokens' => 1500,
        'output_tokens_by_modality' => [['modality' => 'VIDEO', 'tokens' => '1000'], ['modality' => 'audio', 'tokens' => 500]],
    ], 1, [10, 1500, 0, 0, false]],
    'only totals' => [['total_input_tokens' => 10, 'total_output_tokens' => 46000], 1, [10, 46000, 0, 0, false]],
    'thought inside the output' => [['total_input_tokens' => 10, 'total_output_tokens' => 46300, 'total_thought_tokens' => 300, 'total_tokens' => 46310], 1, [10, 46000, 300, 300, false]],
    'output beyond the modalities counts as video' => [[
        'total_input_tokens' => 10,
        'total_output_tokens' => 47000,
        'output_tokens_by_modality' => [['modality' => 'video', 'tokens' => 46000], ['modality' => 'text', 'tokens' => 100]],
    ], 1, [10, 46900, 100, 0, false]],
    'no output numbers' => [['total_input_tokens' => 10], 1, [10, 46336, 0, 0, true]],
    'no input' => [['total_output_tokens' => 46000], 1, [100 + 2 * 1120, 46000, 0, 0, true]],
    'refusal' => [['total_input_tokens' => 10, 'output_tokens_by_modality' => [['modality' => 'text', 'tokens' => 12]]], 0, [10, 0, 12, 0, false]],
]);

it('returns null without a usage object and lists the fields present', function (): void {
    expect(VideoUsage::fromResponse(null, 8, '720p', 0, 1))->toBeNull()
        ->and(VideoUsage::fromResponse([], 8, '720p', 0, 1))->toBeNull()
        ->and(VideoUsage::fromResponse(OmniFakes::usage(), 8, '720p', 0, 1)?->rawShape)->toBe([
            'total_input_tokens', 'total_output_tokens', 'output_tokens_by_modality', 'total_thought_tokens', 'total_tokens',
            'output_tokens_by_modality[video]',
        ]);
});

it('parses the odd usage shapes', function (array $usage, int $videos, array $expected): void {
    $parsed = VideoUsage::fromResponse($usage, 8, '720p', 2, $videos);

    expect($parsed)->not->toBeNull()
        ->and([$parsed->inputTokens, $parsed->videoOutputTokens, $parsed->textOutputTokens, $parsed->thoughtTokens, $parsed->estimated])->toBe($expected);
})->with([
    // a refusal that only reports a total: billed at the dearer video price, never lost
    'refusal with only total_output_tokens' => [['total_input_tokens' => 10, 'total_output_tokens' => 15], 0, [10, 15, 0, 0, false]],
    'thinking larger than the output is separate' => [['total_input_tokens' => 10, 'total_output_tokens' => 100, 'total_thought_tokens' => 500], 1, [10, 100, 500, 500, false]],
    'digit strings' => [['total_input_tokens' => '10', 'total_output_tokens' => '20'], 1, [10, 20, 0, 0, false]],
    'negative count is ignored (estimated)' => [['total_input_tokens' => 10, 'total_output_tokens' => -5], 1, [10, 8 * 5792, 0, 0, true]],
    'fractional count is ignored (estimated)' => [['total_input_tokens' => 10, 'total_output_tokens' => 1.5], 1, [10, 8 * 5792, 0, 0, true]],
    'integral floats' => [['total_input_tokens' => 10.0, 'total_output_tokens' => 46000.0], 1, [10, 46000, 0, 0, false]],
    'thinking inside, proven by the modalities' => [[
        'total_input_tokens' => 10,
        'total_output_tokens' => 1320,
        'total_thought_tokens' => 300,
        'output_tokens_by_modality' => [['modality' => 'video', 'tokens' => 1000], ['modality' => 'text', 'tokens' => 20]],
    ], 1, [10, 1000, 320, 300, false]],
    'modalities without a name or with a negative count are ignored' => [[
        'total_input_tokens' => 10,
        'total_output_tokens' => 100,
        'output_tokens_by_modality' => [['modality' => '', 'tokens' => 5], ['modality' => 'video', 'tokens' => -1]],
    ], 1, [10, 100, 0, 0, false]],
    'no known field (estimated)' => [['x' => 1], 1, [100 + 2 * 1120, 8 * 5792, 0, 0, true]],
]);

it('treats a usage that is not an object as absent', function (): void {
    expect(VideoUsage::fromResponse([1, 2, 3], 8, '720p', 0, 1))->toBeNull()
        ->and(VideoUsage::fromResponse('usage', 8, '720p', 0, 1))->toBeNull();
});

it('reports whether a refusal was billed', function (): void {
    $refusal = VideoUsage::fromResponse(['total_input_tokens' => 10], 8, '720p', 0, 0);
    $billed = VideoUsage::fromResponse(['total_input_tokens' => 10, 'total_output_tokens' => 15], 8, '720p', 0, 0);

    expect($refusal?->hasOutputTokens())->toBeFalse()
        ->and($billed?->hasOutputTokens())->toBeTrue();
});

it('has the Omni prices in force from midnight of 2026-12-06 in São Paulo (03:00 UTC), not before', function (): void {
    $this->seed(ProviderPriceSeeder::class);
    $estimate = VideoUsage::estimate(8, '720p', 0);

    $this->travelTo(CarbonImmutable::parse('2026-12-06 02:00:00', 'UTC'));
    expect(ProviderPrice::currentFor('google', OmniFakes::MODEL.'-output-video'))->toBeNull()
        ->and(fn () => app(VideoCost::class)->costOf(OmniFakes::MODEL, $estimate))->toThrow(MissingPriceException::class);

    $this->travelTo(CarbonImmutable::parse('2026-12-06 03:00:00', 'UTC'));
    expect(ProviderPrice::currentFor('google', OmniFakes::MODEL.'-output-video')?->unit_price_usd)->toBe('12.000000')
        ->and(app(VideoCost::class)->costOf(OmniFakes::MODEL, $estimate))->toBe('0.5562');
});
