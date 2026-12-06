<?php

declare(strict_types=1);

use App\Enums\Renderer;
use App\Models\Channel;
use App\Models\Character;
use App\Models\ProviderPrice;
use App\Models\Template;
use App\Models\User;
use App\Models\Voice;
use Database\Seeders\DemoSeeder;
use Database\Seeders\ProviderPriceSeeder;
use Database\Seeders\TemplateSeeder;

/**
 * @return array<string, int>
 */
function domainRowCounts(): array
{
    return [
        'users' => User::query()->count(),
        'voices' => Voice::withTrashed()->count(),
        'characters' => Character::withTrashed()->count(),
        'channels' => Channel::withTrashed()->count(),
        'templates' => Template::withTrashed()->count(),
        'provider_prices' => ProviderPrice::query()->count(),
    ];
}

it('seeds templates and prices but no user or demo data outside local, and is idempotent', function (): void {
    $this->seed();
    $afterFirstRun = domainRowCounts();
    $this->seed();

    expect($afterFirstRun)->toBe([
        'users' => 0,
        'voices' => 0,
        'characters' => 0,
        'channels' => 0,
        'templates' => 4,
        'provider_prices' => 13,
    ])->and(domainRowCounts())->toBe($afterFirstRun);
});

it('seeds the global timeline and labeled_diagram templates', function (): void {
    $this->seed(TemplateSeeder::class);

    $timeline = Template::query()->whereNull('channel_id')->where('key', 'timeline')->sole();
    $diagram = Template::query()->whereNull('channel_id')->where('key', 'labeled_diagram')->sole();

    expect($timeline->params_schema)->toBeJsonEquivalentTo([
        '$schema' => 'https://json-schema.org/draft/2020-12/schema',
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['year', 'label'],
        'properties' => [
            'year' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 20],
            'label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120],
        ],
    ])->and($diagram->params_schema)->toBeJsonEquivalentTo([
        '$schema' => 'https://json-schema.org/draft/2020-12/schema',
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['diagram'],
        'properties' => [
            'diagram' => ['type' => 'string', 'pattern' => '^[a-z0-9_]+$'],
            'highlight' => ['type' => 'string', 'pattern' => '^[a-z0-9_]+$'],
        ],
    ]);
});

it('seeds the global lottie template (decision 107)', function (): void {
    $this->seed(TemplateSeeder::class);
    $this->seed(TemplateSeeder::class);

    $lottie = Template::query()->whereNull('channel_id')->where('key', 'lottie')->sole();

    expect($lottie->params_schema)->toBeJsonEquivalentTo([
        '$schema' => 'https://json-schema.org/draft/2020-12/schema',
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['animation'],
        'properties' => [
            'animation' => ['type' => 'string', 'pattern' => '^[a-z0-9_]+$', 'maxLength' => 64],
            'layout' => ['enum' => ['full', 'right'], 'default' => 'full'],
        ],
    ]);
});

it('does not overwrite or duplicate global templates changed in the panel', function (): void {
    $this->seed(TemplateSeeder::class);
    Template::query()->where('key', 'timeline')->sole()->update(['params_schema' => ['type' => 'object']]);
    Template::query()->where('key', 'labeled_diagram')->sole()->delete();

    $this->seed(TemplateSeeder::class);

    expect(Template::query()->where('key', 'timeline')->sole()->params_schema)->toBe(['type' => 'object'])
        ->and(Template::query()->where('key', 'labeled_diagram')->exists())->toBeFalse()
        ->and(Template::withTrashed()->count())->toBe(4);
});

it('seeds the global generated_animation template of the animation pilot (decision 110)', function (): void {
    $this->seed(TemplateSeeder::class);
    $this->seed(TemplateSeeder::class);

    $template = Template::query()->whereNull('channel_id')->where('key', 'generated_animation')->sole();

    expect($template->params_schema)->toBeJsonEquivalentTo([
        '$schema' => 'https://json-schema.org/draft/2020-12/schema',
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['brief'],
        'properties' => [
            'brief' => ['type' => 'string', 'minLength' => 20, 'maxLength' => 1500],
            'layout' => ['enum' => ['full', 'right'], 'default' => 'full'],
        ],
    ]);
});

it('seeds the reference prices valid from 2026-12-05 and the Omni prices from 2026-12-06', function (): void {
    $this->seed(ProviderPriceSeeder::class);

    $prices = ProviderPrice::query()->orderBy('sku')->get()
        ->map(fn (ProviderPrice $price): array => [
            $price->provider,
            $price->sku,
            $price->unit_type,
            $price->unit_price_usd,
            $price->valid_from?->toDateString(),
        ])->all();

    expect($prices)->toBe([
        ['anthropic', 'claude-opus-5-5-input', '1M tokens', '4.000000', '2026-12-05'],
        ['anthropic', 'claude-opus-5-5-output', '1M tokens', '20.000000', '2026-12-05'],
        ['google', 'gemini-nano-banana-2.1-1k', 'image', '0.033600', '2026-12-05'],
        ['google', 'gemini-nano-banana-2.1-input', '1M tokens', '1.500000', '2026-12-05'],
        ['google', 'gemini-nano-banana-2.1-output-image', '1M tokens', '30.000000', '2026-12-05'],
        ['google', 'gemini-nano-banana-2.1-output-text', '1M tokens', '7.500000', '2026-12-05'],
        ['google', 'gemini-omni-1.2-flash-input', '1M tokens', '1.500000', '2026-12-06'],
        ['google', 'gemini-omni-1.2-flash-output-text', '1M tokens', '9.000000', '2026-12-06'],
        ['google', 'gemini-omni-1.2-flash-output-video', '1M tokens', '12.000000', '2026-12-06'],
        ['elevenlabs', 'music-credit', '1k credits', '0.165000', '2026-12-05'],
        ['elevenlabs', 'tts-credit', '1k credits', '0.165000', '2026-12-05'],
        ['elevenlabs', 'tts-pro-credit', '1k chars', '0.165000', '2026-12-05'],
        ['google', 'veo-3-1-lite', 'second', '0.050000', '2026-12-05'],
    ]);
});

it('does nothing in DemoSeeder outside the local environment', function (string $environment): void {
    $this->app->detectEnvironment(fn (): string => $environment);

    $this->seed(DemoSeeder::class);

    expect(Channel::withTrashed()->count())->toBe(0)
        ->and(Voice::withTrashed()->count())->toBe(0)
        ->and(Character::withTrashed()->count())->toBe(0);
})->with(['testing', 'production', 'staging']);

it('seeds the demo channel of the contract example in local, once', function (): void {
    $this->app->detectEnvironment(fn (): string => 'local');

    $this->seed();
    $afterFirstRun = domainRowCounts();
    $this->seed();

    $channel = Channel::query()->findOrFail(DemoSeeder::CHANNEL_ID);
    $example = json_decode((string) file_get_contents(base_path('docs/contracts/examples/elevator.v1.json')), true);

    expect($afterFirstRun)->toBe([
        'users' => 0,
        'voices' => 1,
        'characters' => 1,
        'channels' => 1,
        'templates' => 4,
        'provider_prices' => 13,
    ])->and(domainRowCounts())->toBe($afterFirstRun)
        ->and($channel->getKey())->toBe($example['channel_id'])
        ->and($channel->language)->toBe($example['language'])
        ->and($channel->default_renderer)->toBe(Renderer::HyperFrames)
        ->and($channel->budget_long_usd)->toBe('20.00')
        ->and($channel->budget_short_usd)->toBe('1.00')
        ->and($channel->voice)->not->toBeNull()
        ->and($channel->character?->poses)->toBeJsonEquivalentTo([
            'poses' => ['neutral', 'pointing', 'explaining', 'thinking', 'waving'],
            'mouths' => ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'X'],
        ]);
});
