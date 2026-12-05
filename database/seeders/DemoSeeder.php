<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Renderer;
use App\Models\Channel;
use App\Models\Character;
use App\Models\Voice;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Demo voice, character and channel for local development. Does nothing outside the `local` environment.
 *
 * The channel id is the `channel_id` of `docs/contracts/examples/elevator.v1.json`, so the example imports as is.
 * Idempotent: does nothing when that channel already exists (soft-deleted included).
 */
final class DemoSeeder extends Seeder
{
    public const string CHANNEL_ID = '019af3c2-7b1c-7d2e-8f3a-5c6d7e8f9a0b';

    public function run(): void
    {
        if (! app()->environment('local')) {
            return;
        }

        if (Channel::withTrashed()->whereKey(self::CHANNEL_ID)->exists()) {
            return;
        }

        DB::transaction(function (): void {
            $voice = Voice::query()->create([
                'name' => 'Demo Voice',
                'provider' => 'elevenlabs',
                'provider_voice_id' => 'demo-voice-id',
                'model_id' => 'eleven_multilingual_v2',
                'language' => 'en-US',
                'settings' => [
                    'stability' => 0.5,
                    'similarity_boost' => 0.75,
                    'style' => 0.0,
                    'use_speaker_boost' => true,
                ],
            ]);

            $character = Character::query()->create([
                'name' => 'Demo Guide',
                'bible' => 'Friendly, curious guide who explains how everyday things work.',
                'sprite_disk' => 'local',
                'sprite_path' => 'characters/demo-guide',
                'poses' => [
                    'poses' => ['neutral', 'pointing', 'explaining', 'thinking', 'waving'],
                    'mouths' => Character::RHUBARB_MOUTHS,
                ],
            ]);

            $channel = new Channel([
                'name' => 'Demo Channel',
                'slug' => 'demo-channel',
                'language' => 'en-US',
                'voice_id' => $voice->getKey(),
                'character_id' => $character->getKey(),
                'default_renderer' => Renderer::HyperFrames,
                'style' => [
                    'colors' => ['primary' => '#1e40af', 'background' => '#0f172a'],
                    'fonts' => ['heading' => 'Inter', 'body' => 'Inter'],
                    'logo' => null,
                ],
                'bible' => 'Explains everyday engineering to curious adults. Light, precise, no jargon.',
                'budget_long_usd' => '20.00',
                'budget_short_usd' => '1.00',
            ]);
            $channel->id = self::CHANNEL_ID;
            $channel->save();
        });
    }
}
