<?php

declare(strict_types=1);

use App\Domain\Costs\LedgerPriceUsage;
use App\Domain\Costs\PriceUsage;
use App\Exceptions\ImmutableRecordException;
use App\Filament\Resources\ProviderPrices\Pages\ListProviderPrices;
use App\Filament\Resources\ProviderPrices\ProviderPriceResource;
use App\Models\CostLedger;
use App\Models\ProviderPrice;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\QueryException;
use Livewire\Livewire;

it('binds the ledger-backed price usage', function (): void {
    expect(app(PriceUsage::class))->toBeInstanceOf(LedgerPriceUsage::class);
});

it('reports a price as in use once a ledger row references it', function (): void {
    $used = ProviderPrice::factory()->create();
    $unused = ProviderPrice::factory()->create();

    expect($used->isInUse())->toBeFalse();

    CostLedger::factory()->for($used)->create();

    expect($used->isInUse())->toBeTrue()
        ->and($unused->isInUse())->toBeFalse();
});

it('refuses to delete a price referenced by the ledger at model level', function (): void {
    $price = ProviderPrice::factory()->create();
    CostLedger::factory()->for($price)->create();

    expect(fn () => $price->delete())->toThrow(ImmutableRecordException::class)
        ->and(ProviderPrice::query()->whereKey($price->getKey())->exists())->toBeTrue();
});

it('hides delete in the panel for a price in the ledger and allows it for an unused one', function (): void {
    $this->actingAs(User::factory()->create());

    $used = ProviderPrice::factory()->create();
    $unused = ProviderPrice::factory()->create();
    CostLedger::factory()->for($used)->create();

    expect(ProviderPriceResource::canDelete($used))->toBeFalse()
        ->and(ProviderPriceResource::canDelete($unused))->toBeTrue();

    Livewire::test(ListProviderPrices::class)
        ->assertActionHidden(TestAction::make('delete')->table($used))
        ->assertActionVisible(TestAction::make('delete')->table($unused))
        ->callAction(TestAction::make('delete')->table($unused));

    expect(ProviderPrice::query()->whereKey($unused->getKey())->exists())->toBeFalse()
        ->and(ProviderPrice::query()->whereKey($used->getKey())->exists())->toBeTrue();
});

it('is protected by the foreign key when the model guard is bypassed', function (): void {
    $price = ProviderPrice::factory()->create();
    CostLedger::factory()->for($price)->create();

    // A query-builder delete skips the model's deleting guard; the restrict FK still refuses it.
    expect(fn () => ProviderPrice::query()->whereKey($price->getKey())->delete())->toThrow(QueryException::class)
        ->and(ProviderPrice::query()->whereKey($price->getKey())->exists())->toBeTrue();
});
