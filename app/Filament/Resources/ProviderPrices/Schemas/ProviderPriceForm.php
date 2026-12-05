<?php

declare(strict_types=1);

namespace App\Filament\Resources\ProviderPrices\Schemas;

use App\Models\ProviderPrice;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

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
                            ->required()
                            ->maxLength(255),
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
