<?php

declare(strict_types=1);

namespace App\Filament\Resources\ProviderPrices\Schemas;

use App\Domain\Costs\UnitType;
use App\Models\ProviderPrice;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use InvalidArgumentException;

final class ProviderPriceForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Preço')
                    ->description('Para mudar um preço, crie um novo registro com nova data de vigência.')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('provider')
                            ->label('Provedor')
                            ->placeholder('elevenlabs')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('sku')
                            ->label('SKU')
                            ->placeholder('tts-pro-credit')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('unit_type')
                            ->label('Unidade')
                            ->placeholder('1k chars, 1M tokens, second…')
                            ->helperText('Formato: «<quantidade><k|M> <unidade>» ou só a unidade, em minúsculas. Ex.: 1k chars, 1M tokens, second, credits.')
                            ->required()
                            ->maxLength(255)
                            ->rule(fn (Get $get): Closure => self::unitTypeRule($get('provider'), $get('sku'))),
                        TextInput::make('unit_price_usd')
                            ->label('Preço por unidade')
                            ->prefix('US$')
                            ->numeric()
                            ->inputMode('decimal')
                            ->step('0.000001')
                            ->minValue(0)
                            ->maxValue(999999.999999)
                            ->rule('decimal:0,6')
                            ->required(),
                        DatePicker::make('valid_from')
                            ->label('Vigente a partir de')
                            ->required()
                            ->rule(fn (Get $get): Closure => self::uniqueValidFromRule($get('provider'), $get('sku'))),
                    ]),
            ]);
    }

    /**
     * The unit type must parse with {@see UnitType::parse()} (the cost math relies on it), and its base unit must
     * stay the one of the price of the same provider + sku in force today (or, when none is in force yet, of the
     * latest one): costs of a sku are always counted in the same base unit.
     */
    private static function unitTypeRule(mixed $provider, mixed $sku): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($provider, $sku): void {
            if (! is_string($value)) {
                return;
            }

            try {
                $base = UnitType::parse($value)->base;
            } catch (InvalidArgumentException) {
                $fail('Unidade inválida. Use «<quantidade><k|M> <unidade>» ou só a unidade, em minúsculas (palavras ligadas por _): por exemplo «1k chars», «1M tokens», «second» ou «credits».');

                return;
            }

            if (! is_string($provider) || ! is_string($sku) || $provider === '' || $sku === '') {
                return;
            }

            $reference = ProviderPrice::currentFor($provider, $sku)
                ?? ProviderPrice::query()
                    ->where('provider', $provider)
                    ->where('sku', $sku)
                    ->orderByDesc('valid_from')
                    ->first();

            if ($reference === null) {
                return;
            }

            try {
                $referenceBase = UnitType::parse($reference->unit_type)->base;
            } catch (InvalidArgumentException) {
                return; // A legacy unit that cannot be parsed has no base to keep.
            }

            if ($referenceBase !== $base) {
                $fail(sprintf(
                    'A unidade base deve continuar «%s», como no preço vigente deste provedor e SKU («%s»). Para cobrar em outra unidade, use outro SKU.',
                    $referenceBase,
                    $reference->unit_type,
                ));
            }
        };
    }

    /**
     * Unique (provider, sku, valid_from), checked before the database unique index fails.
     */
    private static function uniqueValidFromRule(mixed $provider, mixed $sku): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($provider, $sku): void {
            if (blank($provider) || blank($sku) || ! is_string($value)) {
                return;
            }

            $exists = ProviderPrice::query()
                ->where('provider', $provider)
                ->where('sku', $sku)
                ->whereDate('valid_from', $value)
                ->exists();

            if ($exists) {
                $fail('Já existe um preço deste provedor e SKU com esta data de vigência.');
            }
        };
    }
}
