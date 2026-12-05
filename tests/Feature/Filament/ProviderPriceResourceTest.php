<?php

declare(strict_types=1);

use App\Domain\Costs\PriceUsage;
use App\Exceptions\ImmutableRecordException;
use App\Filament\Resources\ProviderPrices\Pages\CreateProviderPrice;
use App\Filament\Resources\ProviderPrices\Pages\ListProviderPrices;
use App\Filament\Resources\ProviderPrices\ProviderPriceResource;
use App\Models\ProviderPrice;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create());
});

/**
 * @return array<string, mixed>
 */
function validPriceForm(array $overrides = []): array
{
    return [
        'provider' => 'elevenlabs',
        'sku' => 'tts-pro-credit',
        'unit_type' => '1k chars',
        'unit_price_usd' => '0.165',
        'valid_from' => '2026-12-05',
        ...$overrides,
    ];
}

/**
 * Binds a PriceUsage that reports the given prices as used by recorded costs.
 */
function pricesInUse(ProviderPrice ...$prices): void
{
    $keys = array_map(fn (ProviderPrice $price): string => $price->getKey(), $prices);

    app()->instance(PriceUsage::class, new readonly class($keys) implements PriceUsage
    {
        /**
         * @param  list<string>  $keys
         */
        public function __construct(private array $keys) {}

        public function isInUse(ProviderPrice $price): bool
        {
            return in_array($price->getKey(), $this->keys, true);
        }
    });
}

it('lists prices', function (): void {
    $price = ProviderPrice::factory()->create([
        'unit_price_usd' => '0.165000',
        'valid_from' => '2026-12-05',
    ]);

    Livewire::test(ListProviderPrices::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$price])
        ->assertTableColumnStateSet('unit_price_usd', '0.165000', $price)
        ->assertTableColumnFormattedStateSet('valid_from', '05/12/2026', $price);
});

it('filters prices by provider', function (): void {
    $elevenlabs = ProviderPrice::factory()->create(['provider' => 'elevenlabs']);
    $anthropic = ProviderPrice::factory()->create(['provider' => 'anthropic']);

    Livewire::test(ListProviderPrices::class)
        ->filterTable('provider', 'anthropic')
        ->assertCanSeeTableRecords([$anthropic])
        ->assertCanNotSeeTableRecords([$elevenlabs]);
});

it('marks the price in force today with the "Vigente" badge', function (): void {
    $this->travelTo('2026-12-10 12:00:00');

    $old = ProviderPrice::factory()->create(['provider' => 'anthropic', 'sku' => 'opus-input', 'valid_from' => '2026-01-01']);
    $current = ProviderPrice::factory()->create(['provider' => 'anthropic', 'sku' => 'opus-input', 'valid_from' => '2026-12-05']);
    $future = ProviderPrice::factory()->create(['provider' => 'anthropic', 'sku' => 'opus-input', 'valid_from' => '2027-01-01']);
    $otherSku = ProviderPrice::factory()->create(['provider' => 'anthropic', 'sku' => 'opus-output', 'valid_from' => '2026-01-01']);

    Livewire::test(ListProviderPrices::class)
        ->assertTableColumnStateSet('current', 'Vigente', $current)
        ->assertTableColumnStateSet('current', 'Vigente', $otherSku)
        ->assertTableColumnStateSet('current', null, $old)
        ->assertTableColumnStateSet('current', null, $future);
});

it('creates a price', function (): void {
    Livewire::test(CreateProviderPrice::class)
        ->fillForm(validPriceForm())
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect(ProviderPriceResource::getUrl('index'));

    $price = ProviderPrice::query()->sole();

    expect($price->unit_price_usd)->toBe('0.165000')
        ->and($price->valid_from->toDateString())->toBe('2026-12-05');
});

it('validates required fields and formats', function (array $data, array $errors): void {
    Livewire::test(CreateProviderPrice::class)
        ->fillForm(validPriceForm($data))
        ->call('create')
        ->assertHasFormErrors($errors);

    expect(ProviderPrice::query()->count())->toBe(0);
})->with([
    'provider is required' => [['provider' => null], ['provider' => 'required']],
    'sku is required' => [['sku' => null], ['sku' => 'required']],
    'unit type is required' => [['unit_type' => null], ['unit_type' => 'required']],
    'price is required' => [['unit_price_usd' => null], ['unit_price_usd' => 'required']],
    'price is numeric' => [['unit_price_usd' => 'abc'], ['unit_price_usd' => 'numeric']],
    'price not negative' => [['unit_price_usd' => '-0.01'], ['unit_price_usd' => 'min']],
    'price up to 6 decimals' => [['unit_price_usd' => '0.1234567'], ['unit_price_usd' => 'decimal']],
    'valid from is required' => [['valid_from' => null], ['valid_from' => 'required']],
]);

it('rejects a duplicate provider, sku and valid_from with a pt_BR message', function (): void {
    ProviderPrice::factory()->create(validPriceForm());

    $errors = Livewire::test(CreateProviderPrice::class)
        ->fillForm(validPriceForm(['unit_price_usd' => '0.2']))
        ->call('create')
        ->assertHasFormErrors(['valid_from'])
        ->errors();

    expect($errors->first('data.valid_from'))
        ->toBe('Já existe um preço deste provedor e SKU com esta data de vigência.')
        ->and(ProviderPrice::query()->count())->toBe(1);
});

it('allows the same provider and sku with a new valid_from', function (): void {
    ProviderPrice::factory()->create(validPriceForm());

    Livewire::test(CreateProviderPrice::class)
        ->fillForm(validPriceForm(['valid_from' => '2027-01-01']))
        ->call('create')
        ->assertHasNoFormErrors();

    expect(ProviderPrice::query()->count())->toBe(2);
});

describe('unit type (review M3)', function (): void {
    it('accepts the forms the cost math understands', function (string $unitType): void {
        Livewire::test(CreateProviderPrice::class)
            ->fillForm(validPriceForm(['sku' => 'new-sku', 'unit_type' => $unitType]))
            ->call('create')
            ->assertHasNoFormErrors();

        expect(ProviderPrice::query()->sole()->unit_type)->toBe($unitType);
    })->with(['1k chars', '1M tokens', 'second', 'credits', '1000 output_tokens']);

    it('refuses a unit type that does not parse, with a pt_BR message listing the accepted forms', function (string $unitType): void {
        $errors = Livewire::test(CreateProviderPrice::class)
            ->fillForm(validPriceForm(['unit_type' => $unitType]))
            ->call('create')
            ->assertHasFormErrors(['unit_type'])
            ->errors();

        expect($errors->first('data.unit_type'))
            ->toBe('Unidade inválida. Use «<quantidade><k|M> <unidade>» ou só a unidade, em minúsculas (palavras ligadas por _): por exemplo «1k chars», «1M tokens», «second» ou «credits».')
            ->and(ProviderPrice::query()->count())->toBe(0);
    })->with(['per thousand chars', '1K chars', 'chars/1k', '1.5k chars', '1000']);

    it('refuses a new price whose base differs from the price in force for the same provider and sku', function (): void {
        $this->travelTo('2026-12-10 12:00:00');
        ProviderPrice::factory()->create(validPriceForm(['unit_type' => '1k chars', 'valid_from' => '2026-12-05']));

        $errors = Livewire::test(CreateProviderPrice::class)
            ->fillForm(validPriceForm(['unit_type' => '1k credits', 'valid_from' => '2027-01-01']))
            ->call('create')
            ->assertHasFormErrors(['unit_type'])
            ->errors();

        expect($errors->first('data.unit_type'))
            ->toBe('A unidade base deve continuar «chars», como no preço vigente deste provedor e SKU («1k chars»). Para cobrar em outra unidade, use outro SKU.')
            ->and(ProviderPrice::query()->count())->toBe(1);
    });

    it('allows a new scale with the same base, and another base on another sku or provider', function (): void {
        $this->travelTo('2026-12-10 12:00:00');
        ProviderPrice::factory()->create(validPriceForm(['unit_type' => '1k chars', 'valid_from' => '2026-12-05']));

        foreach ([
            ['unit_type' => '1M chars', 'valid_from' => '2027-01-01'],
            ['sku' => 'tts-other', 'unit_type' => '1k credits'],
            ['provider' => 'acme', 'unit_type' => 'second'],
        ] as $overrides) {
            Livewire::test(CreateProviderPrice::class)
                ->fillForm(validPriceForm($overrides))
                ->call('create')
                ->assertHasNoFormErrors();
        }

        expect(ProviderPrice::query()->count())->toBe(4);
    });

    it('compares with the latest price when none is in force yet', function (): void {
        $this->travelTo('2026-12-10 12:00:00');
        ProviderPrice::factory()->create(validPriceForm(['unit_type' => '1M tokens', 'valid_from' => '2027-02-01']));

        Livewire::test(CreateProviderPrice::class)
            ->fillForm(validPriceForm(['unit_type' => '1k chars', 'valid_from' => '2027-01-01']))
            ->call('create')
            ->assertHasFormErrors(['unit_type']);

        expect(ProviderPrice::query()->count())->toBe(1);
    });
});

describe('never editable (decision 40)', function (): void {
    it('has no edit page or route', function (): void {
        $price = ProviderPrice::factory()->create();

        expect(ProviderPriceResource::getPages())->not->toHaveKey('edit')
            ->and(ProviderPriceResource::hasPage('edit'))->toBeFalse()
            ->and(ProviderPriceResource::canEdit($price))->toBeFalse()
            ->and(Route::has('filament.admin.resources.provider-prices.edit'))->toBeFalse();
    });

    it('has no edit action in the table and no bulk actions', function (): void {
        $price = ProviderPrice::factory()->create();

        $component = Livewire::test(ListProviderPrices::class)
            ->assertActionDoesNotExist(TestAction::make('edit')->table($price));

        $table = $component->instance()->getTable();

        expect($table->getBulkActions())->toBe([])
            ->and($table->isSelectionEnabled())->toBeFalse();
    });
});

describe('delete', function (): void {
    it('deletes an unused price', function (): void {
        $price = ProviderPrice::factory()->create();

        Livewire::test(ListProviderPrices::class)
            ->assertActionVisible(TestAction::make('delete')->table($price))
            ->callAction(TestAction::make('delete')->table($price));

        expect(ProviderPrice::query()->find($price->getKey()))->toBeNull();
    });

    it('hides delete for a price in use through Filament authorization', function (): void {
        $used = ProviderPrice::factory()->create();
        $unused = ProviderPrice::factory()->create();
        pricesInUse($used);

        expect($used->isInUse())->toBeTrue()
            ->and($unused->isInUse())->toBeFalse();

        Livewire::test(ListProviderPrices::class)
            ->assertActionHidden(TestAction::make('delete')->table($used))
            ->assertActionVisible(TestAction::make('delete')->table($unused));

        expect(ProviderPriceResource::getDeleteAuthorizationResponse($used)->message())
            ->toBe(ProviderPriceResource::PRICE_IN_USE_MESSAGE)
            ->and(ProviderPriceResource::canDelete($used))->toBeFalse()
            ->and(ProviderPriceResource::canDelete($unused))->toBeTrue();
    });

    it('reports prices as unused by default', function (): void {
        expect(ProviderPrice::factory()->create()->isInUse())->toBeFalse();
    });

    it('refuses the delete when the price is in use by the time it is submitted', function (): void {
        $price = ProviderPrice::factory()->create();

        $component = Livewire::test(ListProviderPrices::class)
            ->mountAction(TestAction::make('delete')->table($price))
            ->assertActionMounted(TestAction::make('delete')->table($price));

        // A cost referenced the price while the confirmation modal was open.
        pricesInUse($price);

        $component->callMountedAction()
            // Refused by the authorization before the action runs, so the model guard is never reached.
            ->assertNotNotified('Não foi possível excluir o preço');

        expect(ProviderPrice::query()->find($price->getKey()))->not->toBeNull();
    });

    it('shows a failure notification when the price becomes in use during the delete', function (): void {
        $price = ProviderPrice::factory()->create();

        // Unused while Filament authorizes the action; in use once Model::delete() runs (the model guard sees it).
        app()->instance(PriceUsage::class, new class implements PriceUsage
        {
            public function isInUse(ProviderPrice $price): bool
            {
                foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                    if (($frame['function'] ?? null) === 'delete' && ($frame['class'] ?? null) === Model::class) {
                        return true;
                    }
                }

                return false;
            }
        });

        Livewire::test(ListProviderPrices::class)
            ->assertActionVisible(TestAction::make('delete')->table($price))
            ->callAction(TestAction::make('delete')->table($price))
            ->assertHasNoErrors()
            ->assertNotified('Não foi possível excluir o preço');

        expect(ProviderPrice::query()->find($price->getKey()))->not->toBeNull();
    });

    it('refuses to delete a price in use at model level', function (): void {
        $used = ProviderPrice::factory()->create();
        pricesInUse($used);

        expect(fn () => $used->delete())->toThrow(ImmutableRecordException::class);
        expect(ProviderPrice::query()->find($used->getKey()))->not->toBeNull();
    });

    it('still deletes an unused price at model level', function (): void {
        $unused = ProviderPrice::factory()->create();
        pricesInUse(ProviderPrice::factory()->create());

        $unused->delete();

        expect(ProviderPrice::query()->find($unused->getKey()))->toBeNull();
    });
});
