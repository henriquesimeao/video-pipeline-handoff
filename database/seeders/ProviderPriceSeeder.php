<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\ProviderPrice;
use Illuminate\Database\Seeder;

/**
 * Reference prices checked on 2026-12-05 (CLAUDE.md, "Controle de custos"). Runs in every environment.
 *
 * Idempotent: a row is created only when (provider, sku, valid_from) does not exist yet. Prices are immutable,
 * so existing rows are never changed.
 */
final class ProviderPriceSeeder extends Seeder
{
    private const string VALID_FROM = '2026-12-05';

    public function run(): void
    {
        foreach ($this->prices() as [$provider, $sku, $unitType, $unitPriceUsd]) {
            ProviderPrice::query()->firstOrCreate(
                ['provider' => $provider, 'sku' => $sku, 'valid_from' => self::VALID_FROM],
                ['unit_type' => $unitType, 'unit_price_usd' => $unitPriceUsd],
            );
        }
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
