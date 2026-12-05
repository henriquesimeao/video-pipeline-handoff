<?php

declare(strict_types=1);

use App\Domain\Costs\CostEstimator;
use App\Domain\Costs\CostRecorder;
use App\Exceptions\MissingPriceException;
use App\Models\Channel;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\ProviderPrice;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Video;
use Illuminate\Support\Carbon;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));

    $this->ttsPrice = ProviderPrice::factory()->create([
        'provider' => 'elevenlabs', 'sku' => 'tts-pro-credit', 'unit_type' => '1k chars',
        'unit_price_usd' => '0.165000', 'valid_from' => '2026-12-05',
    ]);
    $this->channel = Channel::factory()->create();
    $this->video = Video::factory()
        ->for(ScriptRevision::factory()->for(Script::factory()->for($this->channel)))
        ->create();
});

describe('CostRecorder::record', function (): void {
    it('records the task example: 12 345 chars at 0.165000 per 1k chars', function (): void {
        $step = PipelineStep::factory()->for($this->video)->audio('s001')->create();

        $entry = app(CostRecorder::class)->record(
            'elevenlabs', 'tts-pro-credit', 'tts', 12345, $this->channel, $this->video, $step,
        )->refresh();

        expect($entry->channel_id)->toBe($this->channel->getKey())
            ->and($entry->video_id)->toBe($this->video->getKey())
            ->and($entry->pipeline_step_id)->toBe($step->getKey())
            ->and($entry->provider_price_id)->toBe($this->ttsPrice->getKey())
            ->and($entry->provider)->toBe('elevenlabs')
            ->and($entry->operation)->toBe('tts')
            ->and($entry->units)->toBe('12345.0000')
            ->and($entry->unit_type)->toBe('chars')
            ->and($entry->cost_usd)->toBe('2.0369');
    });

    it('records a cost of the channel without video', function (): void {
        ProviderPrice::factory()->create([
            'provider' => 'anthropic', 'sku' => 'claude-opus-5-5-output', 'unit_type' => '1M tokens',
            'unit_price_usd' => '20.000000', 'valid_from' => '2026-12-05',
        ]);

        $entry = app(CostRecorder::class)->record('anthropic', 'claude-opus-5-5-output', 'seo', '1500', $this->channel)->refresh();

        expect($entry->video_id)->toBeNull()
            ->and($entry->pipeline_step_id)->toBeNull()
            ->and($entry->units)->toBe('1500.0000')
            ->and($entry->unit_type)->toBe('tokens')
            ->and($entry->cost_usd)->toBe('0.0300');
    });

    it('stores fractional base units and rounds the cost half-up', function (): void {
        ProviderPrice::factory()->create([
            'provider' => 'google', 'sku' => 'veo-3-1-lite', 'unit_type' => 'second',
            'unit_price_usd' => '0.050000', 'valid_from' => '2026-12-05',
        ]);

        // 8.12345 s → 8.1235 s stored (half-up); cost = 8.1235 × 0.05 = 0.406175 → 0.4062.
        $entry = app(CostRecorder::class)->record('google', 'veo-3-1-lite', 'video', '8.12345', $this->channel, $this->video)->refresh();

        expect($entry->units)->toBe('8.1235')
            ->and($entry->unit_type)->toBe('second')
            ->and($entry->cost_usd)->toBe('0.4062');
    });

    it('uses the price in force at the given moment, in São Paulo time', function (): void {
        $newPrice = ProviderPrice::factory()->create([
            'provider' => 'elevenlabs', 'sku' => 'tts-pro-credit', 'unit_type' => '1k chars',
            'unit_price_usd' => '0.200000', 'valid_from' => '2026-12-12',
        ]);
        $recorder = app(CostRecorder::class);

        // 22:30 on the 11th in São Paulo: still the old price.
        $before = $recorder->record('elevenlabs', 'tts-pro-credit', 'tts', 1000, $this->channel, at: Carbon::parse('2026-12-12 01:30:00', 'UTC'));
        $after = $recorder->record('elevenlabs', 'tts-pro-credit', 'tts', 1000, $this->channel, at: Carbon::parse('2026-12-12 03:00:00', 'UTC'));

        expect($before->provider_price_id)->toBe($this->ttsPrice->getKey())
            ->and($before->refresh()->cost_usd)->toBe('0.1650')
            ->and($after->provider_price_id)->toBe($newPrice->getKey())
            ->and($after->refresh()->cost_usd)->toBe('0.2000');
    });

    it('takes the video from the step when only the step is given', function (): void {
        $step = PipelineStep::factory()->for($this->video)->create();

        $entry = app(CostRecorder::class)->record('elevenlabs', 'tts-pro-credit', 'tts', 10, $this->channel, step: $step);

        expect($entry->video_id)->toBe($this->video->getKey());
    });

    it('throws MissingPriceException with provider and sku when no price is in force', function (): void {
        try {
            app(CostRecorder::class)->record('elevenlabs', 'unknown-sku', 'tts', 10, $this->channel);
            $this->fail('Expected MissingPriceException.');
        } catch (MissingPriceException $exception) {
            expect($exception->provider)->toBe('elevenlabs')
                ->and($exception->sku)->toBe('unknown-sku')
                ->and($exception->getMessage())->toContain('elevenlabs')->toContain('unknown-sku');
        }

        expect(CostLedger::query()->count())->toBe(0);
    });

    it('throws MissingPriceException before the first price', function (): void {
        expect(fn () => app(CostRecorder::class)->record(
            'elevenlabs', 'tts-pro-credit', 'tts', 10, $this->channel, at: Carbon::parse('2026-12-04 12:00:00', 'UTC'),
        ))->toThrow(MissingPriceException::class);
    });

    it('refuses invalid units', function (string|int $units): void {
        expect(fn () => app(CostRecorder::class)->record('elevenlabs', 'tts-pro-credit', 'tts', $units, $this->channel))
            ->toThrow(InvalidArgumentException::class);

        expect(CostLedger::query()->count())->toBe(0);
    })->with([
        'negative int' => [-1],
        'negative string' => ['-0.5'],
        'not a number' => ['abc'],
        'exponent' => ['1e3'],
    ]);

    it('refuses a video of another channel', function (): void {
        expect(fn () => app(CostRecorder::class)->record(
            'elevenlabs', 'tts-pro-credit', 'tts', 10, Channel::factory()->create(), $this->video,
        ))->toThrow(InvalidArgumentException::class, 'channel');
    });

    it('refuses a step of another video', function (): void {
        $otherStep = PipelineStep::factory()->create();

        expect(fn () => app(CostRecorder::class)->record(
            'elevenlabs', 'tts-pro-credit', 'tts', 10, $this->channel, $this->video, $otherStep,
        ))->toThrow(InvalidArgumentException::class, 'step');
    });
});

describe('CostEstimator::estimate', function (): void {
    it('returns the same cost as the recorder without writing anything', function (): void {
        $estimate = app(CostEstimator::class)->estimate('elevenlabs', 'tts-pro-credit', '12345');

        expect($estimate)->toBe('2.0369')
            ->and(CostLedger::query()->count())->toBe(0);
    });

    it('uses the price in force at the given moment', function (): void {
        ProviderPrice::factory()->create([
            'provider' => 'elevenlabs', 'sku' => 'tts-pro-credit', 'unit_type' => '1k chars',
            'unit_price_usd' => '0.200000', 'valid_from' => '2027-01-01',
        ]);

        expect(app(CostEstimator::class)->estimate('elevenlabs', 'tts-pro-credit', 1000, Carbon::parse('2027-01-01 12:00:00', 'UTC')))
            ->toBe('0.2000');
    });

    it('throws MissingPriceException when no price is in force', function (): void {
        expect(fn () => app(CostEstimator::class)->estimate('nobody', 'nothing', 1))
            ->toThrow(MissingPriceException::class);
    });

    it('throws for a price whose unit type cannot be parsed', function (): void {
        ProviderPrice::factory()->create([
            'provider' => 'acme', 'sku' => 'weird', 'unit_type' => 'per thousand chars',
            'unit_price_usd' => '1.000000', 'valid_from' => '2026-12-05',
        ]);

        expect(fn () => app(CostEstimator::class)->estimate('acme', 'weird', 1))
            ->toThrow(InvalidArgumentException::class, 'per thousand chars');
    });
});

describe('expected base unit (review M3)', function (): void {
    it('records and estimates when the price base matches', function (): void {
        $entry = app(CostRecorder::class)->record(
            'elevenlabs', 'tts-pro-credit', 'tts', 1000, $this->channel, $this->video, expectedBase: 'chars',
        );

        expect($entry->refresh()->unit_type)->toBe('chars')
            ->and(app(CostEstimator::class)->estimate('elevenlabs', 'tts-pro-credit', 1000, expectedBase: 'chars'))
            ->toBe('0.1650');
    });

    it('refuses to record against a price with another base, before writing', function (): void {
        // The price in force changed unit (e.g. created outside the panel): units counted in chars would be mispriced.
        ProviderPrice::factory()->create([
            'provider' => 'elevenlabs', 'sku' => 'tts-pro-credit', 'unit_type' => '1k credits',
            'unit_price_usd' => '0.165000', 'valid_from' => '2026-12-08',
        ]);

        expect(fn () => app(CostRecorder::class)->record(
            'elevenlabs', 'tts-pro-credit', 'tts', 1000, $this->channel, $this->video, expectedBase: 'chars',
        ))->toThrow(InvalidArgumentException::class, '"credits" (1k credits), but the units were counted in "chars"');

        expect(CostLedger::query()->count())->toBe(0);
    });

    it('refuses to estimate against a price with another base', function (): void {
        expect(fn () => app(CostEstimator::class)->estimate('elevenlabs', 'tts-pro-credit', 1000, expectedBase: 'tokens'))
            ->toThrow(InvalidArgumentException::class, 'tokens');
    });

    it('does not check the base when none is expected', function (): void {
        expect(app(CostEstimator::class)->estimate('elevenlabs', 'tts-pro-credit', 1000))->toBe('0.1650');
    });
});

describe('column ranges (review L2)', function (): void {
    it('refuses units that do not fit decimal(14,4), before writing', function (string $units): void {
        expect(fn () => app(CostRecorder::class)->record('elevenlabs', 'tts-pro-credit', 'tts', $units, $this->channel))
            ->toThrow(InvalidArgumentException::class, '9999999999.9999');

        expect(CostLedger::query()->count())->toBe(0);
    })->with([
        'eleven integer digits' => ['10000000000'],
        'rounds up past the maximum' => ['9999999999.99995'],
    ]);

    it('refuses a cost that does not fit decimal(10,4), before writing', function (): void {
        ProviderPrice::factory()->create([
            'provider' => 'google', 'sku' => 'veo-3-1-lite', 'unit_type' => 'second',
            'unit_price_usd' => '1.000000', 'valid_from' => '2026-12-05',
        ]);

        // 1 000 000 s × US$ 1 = US$ 1 000 000, above 999 999.9999.
        expect(fn () => app(CostRecorder::class)->record('google', 'veo-3-1-lite', 'video', 1_000_000, $this->channel))
            ->toThrow(InvalidArgumentException::class, 'cost_usd');

        expect(CostLedger::query()->count())->toBe(0);
    });

    it('records the largest units and cost that fit', function (): void {
        ProviderPrice::factory()->create([
            'provider' => 'google', 'sku' => 'veo-3-1-lite', 'unit_type' => 'second',
            'unit_price_usd' => '1.000000', 'valid_from' => '2026-12-05',
        ]);
        ProviderPrice::factory()->create([
            'provider' => 'acme', 'sku' => 'cheap', 'unit_type' => '1M tokens',
            'unit_price_usd' => '0.000001', 'valid_from' => '2026-12-05',
        ]);
        $recorder = app(CostRecorder::class);

        $maxCost = $recorder->record('google', 'veo-3-1-lite', 'video', '999999.9999', $this->channel)->refresh();
        $maxUnits = $recorder->record('acme', 'cheap', 'test', '9999999999.9999', $this->channel)->refresh();

        expect($maxCost->cost_usd)->toBe('999999.9999')
            ->and($maxUnits->units)->toBe('9999999999.9999')
            ->and($maxUnits->cost_usd)->toBe('0.0100');
    });
});
