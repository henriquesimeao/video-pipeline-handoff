<?php

declare(strict_types=1);

use App\Domain\Costs\ProviderQuota;
use App\Domain\Costs\QuotaCheck;
use App\Domain\Costs\QuotaGate;
use App\Models\ProviderQuotaApproval;
use App\Models\User;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    // ElevenLabs reports the reset as a unix timestamp (next_character_count_reset_unix).
    $this->resetsAt = CarbonImmutable::createFromTimestamp(1_799_000_000, 'UTC');
    $this->quota = new ProviderQuota('elevenlabs', used: 590_000, limit: 600_000, resetsAt: $this->resetsAt);
});

it('allows a request inside the quota', function (): void {
    $check = app(QuotaGate::class)->check($this->quota, 10_000);

    expect($check)->toBeInstanceOf(QuotaCheck::class)
        ->and($check->allowed)->toBeTrue()
        ->and($check->used)->toBe(590_000)
        ->and($check->limit)->toBe(600_000)
        ->and($check->approvedExtra)->toBe(0)
        ->and($check->available)->toBe(10_000)
        ->and($check->shortfall)->toBe(0);
});

it('refuses a request over the quota and reports the shortfall', function (): void {
    $check = app(QuotaGate::class)->check($this->quota, 12_500);

    expect($check->allowed)->toBeFalse()
        ->and($check->available)->toBe(10_000)
        ->and($check->shortfall)->toBe(2_500);
});

it('never reports negative availability when usage already passed the limit', function (): void {
    $check = app(QuotaGate::class)->check(new ProviderQuota('elevenlabs', 610_000, 600_000, $this->resetsAt), 100);

    expect($check->allowed)->toBeFalse()
        ->and($check->available)->toBe(0)
        ->and($check->shortfall)->toBe(10_100);
});

it('allows the request after an approval for the same cycle', function (): void {
    $gate = app(QuotaGate::class);

    $approval = $gate->approve($this->quota, 5_000, $this->user, 'Mês com mais vídeos')->refresh();
    $check = $gate->check($this->quota, 12_500);

    expect($approval->provider)->toBe('elevenlabs')
        ->and($approval->cycle_resets_at?->equalTo($this->resetsAt))->toBeTrue()
        ->and($approval->extra_units)->toBe(5_000)
        ->and($approval->approved_by)->toBe($this->user->getKey())
        ->and($approval->approved_at)->not->toBeNull()
        ->and($approval->note)->toBe('Mês com mais vídeos')
        ->and($check->allowed)->toBeTrue()
        ->and($check->approvedExtra)->toBe(5_000)
        ->and($check->available)->toBe(15_000)
        ->and($check->shortfall)->toBe(0);
});

it('ignores approvals of a previous cycle and of other providers', function (): void {
    ProviderQuotaApproval::factory()->forCycle('elevenlabs', $this->resetsAt->subMonth())->create(['extra_units' => 50_000]);
    ProviderQuotaApproval::factory()->forCycle('elevenlabs', $this->resetsAt->addSecond())->create(['extra_units' => 50_000]);
    ProviderQuotaApproval::factory()->forCycle('anthropic', $this->resetsAt)->create(['extra_units' => 50_000]);

    $check = app(QuotaGate::class)->check($this->quota, 12_500);

    expect($check->approvedExtra)->toBe(0)
        ->and($check->allowed)->toBeFalse();
});

it('adds up approvals of the same cycle', function (): void {
    $gate = app(QuotaGate::class);
    $gate->approve($this->quota, 1_000, $this->user);
    $gate->approve($this->quota, 1_500, $this->user);

    $check = $gate->check($this->quota, 12_500);

    expect($check->approvedExtra)->toBe(2_500)
        ->and($check->allowed)->toBeTrue()
        ->and($gate->check($this->quota, 12_501)->allowed)->toBeFalse();
});

it('matches the cycle at second precision whatever the timezone of resetsAt', function (): void {
    $gate = app(QuotaGate::class);
    $gate->approve($this->quota, 5_000, $this->user);

    $sameInstantInSaoPaulo = new ProviderQuota(
        'elevenlabs', 590_000, 600_000, $this->resetsAt->setTimezone('America/Sao_Paulo')->addMilliseconds(400),
    );
    $oneSecondLater = new ProviderQuota('elevenlabs', 590_000, 600_000, $this->resetsAt->addSecond());

    expect($gate->check($sameInstantInSaoPaulo, 0)->approvedExtra)->toBe(5_000)
        ->and($gate->check($oneSecondLater, 0)->approvedExtra)->toBe(0);
});

it('stores the cycle in UTC', function (): void {
    $quotaInSaoPaulo = new ProviderQuota('elevenlabs', 0, 600_000, $this->resetsAt->setTimezone('America/Sao_Paulo'));

    $approval = app(QuotaGate::class)->approve($quotaInSaoPaulo, 100, $this->user);

    expect($approval->fresh()?->getRawOriginal('cycle_resets_at'))->toBe($this->resetsAt->format('Y-m-d H:i:s'));
});

it('refuses negative units needed', function (): void {
    expect(fn () => app(QuotaGate::class)->check($this->quota, -1))->toThrow(InvalidArgumentException::class);
});

it('refuses approvals without extra units', function (int $extra): void {
    expect(fn () => app(QuotaGate::class)->approve($this->quota, $extra, $this->user))->toThrow(InvalidArgumentException::class);

    expect(ProviderQuotaApproval::query()->count())->toBe(0);
})->with([0, -10]);

it('refuses a quota with negative values', function (): void {
    expect(fn () => new ProviderQuota('elevenlabs', -1, 600_000, $this->resetsAt))->toThrow(InvalidArgumentException::class);
});

it('refuses extra units that do not fit the unsigned int column, before writing', function (): void {
    expect(fn () => app(QuotaGate::class)->approve($this->quota, QuotaGate::MAX_EXTRA_UNITS + 1, $this->user))
        ->toThrow(InvalidArgumentException::class, '4294967295');

    expect(ProviderQuotaApproval::query()->count())->toBe(0);
});

it('records the largest extra units that fit', function (): void {
    $approval = app(QuotaGate::class)->approve($this->quota, QuotaGate::MAX_EXTRA_UNITS, $this->user)->refresh();

    expect($approval->extra_units)->toBe(4_294_967_295);
});
