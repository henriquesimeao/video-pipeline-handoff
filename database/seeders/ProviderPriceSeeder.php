<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\ProviderPrice;
use Illuminate\Database\Seeder;

/**
 * Reference prices checked on 2026-12-05 (CLAUDE.md, "Controle de custos"), plus the Gemini Omni prices checked on
 * 2026-12-06. Runs in every environment.
 *
 * `valid_from` is a fixed São Paulo date per row (decision 58), never "today": the bootstrap seeds on every start
 * (decision 42) and a moving date would add a row each day.
 *
 * Idempotent: a row is created only when (provider, sku, valid_from) does not exist yet. Prices are immutable,
 * so existing rows are never changed.
 */
final class ProviderPriceSeeder extends Seeder
{
    private const string VALID_FROM = '2026-12-05';

    /** Gemini Omni 1.2 Flash (decision 104), checked on this date. */
    private const string OMNI_VALID_FROM = '2026-12-06';

    public function run(): void
    {
        $prices = [
            ...array_map(fn (array $price): array => [...$price, self::VALID_FROM], $this->prices()),
            ...array_map(fn (array $price): array => [...$price, self::OMNI_VALID_FROM], $this->omniPrices()),
        ];

        foreach ($prices as [$provider, $sku, $unitType, $unitPriceUsd, $validFrom]) {
            ProviderPrice::query()->firstOrCreate(
                ['provider' => $provider, 'sku' => $sku, 'valid_from' => $validFrom],
                ['unit_type' => $unitType, 'unit_price_usd' => $unitPriceUsd],
            );
        }
    }

    /**
     * Gemini Omni 1.2 Flash, Standard tier, per 1M tokens: input (text and reference images), video output (audio
     * included) and text output (with thinking).
     *
     * @return list<array{string, string, string, string}>
     */
    private function omniPrices(): array
    {
        return [
            ['google', 'gemini-omni-1.2-flash-input', '1M tokens', '1.500000'],
            ['google', 'gemini-omni-1.2-flash-output-video', '1M tokens', '12.000000'],
            ['google', 'gemini-omni-1.2-flash-output-text', '1M tokens', '9.000000'],
        ];
    }

    /**
     * @return list<array{string, string, string, string}>
     */
    private function prices(): array
    {
        return [
            // ElevenLabs Pro: US$ 99 / 600k credits (1 credit per character) × 1000.
            // Kept for history (prices are immutable); unused since decision 64.
            ['elevenlabs', 'tts-pro-credit', '1k chars', '0.165000'],
            // Decision 64: cost_ledger records credits (characters × the model's credits_per_char).
            ['elevenlabs', 'tts-credit', '1k credits', '0.165000'],
            // Decision 80: ElevenLabs Music consumes the same subscription credits, at the same price per credit.
            ['elevenlabs', 'music-credit', '1k credits', '0.165000'],
            ['anthropic', 'claude-opus-5-5-input', '1M tokens', '4.000000'],
            ['anthropic', 'claude-opus-5-5-output', '1M tokens', '20.000000'],
            ['google', 'veo-3-1-lite', 'second', '0.050000'],
            // Decision 72: Gemini image, 1K, per image. Kept for history (prices are immutable); unused since decision 88.
            ['google', 'gemini-nano-banana-2.1-1k', 'image', '0.033600'],
            // Decision 88: Gemini image cost by the real tokens of the response (Standard tier).
            ['google', 'gemini-nano-banana-2.1-input', '1M tokens', '1.500000'],
            ['google', 'gemini-nano-banana-2.1-output-text', '1M tokens', '7.500000'],
            ['google', 'gemini-nano-banana-2.1-output-image', '1M tokens', '30.000000'],
        ];
    }
}
