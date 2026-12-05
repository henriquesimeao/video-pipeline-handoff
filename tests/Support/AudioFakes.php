<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Channel;
use App\Models\ProviderPrice;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Voice;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Records and a fake ElevenLabs API for the audio production tests (T09). Never calls the real API.
 */
final class AudioFakes
{
    /** 0.5 s of 16-bit mono PCM at 44.1 kHz: every fake scene lasts exactly 500 ms. */
    public const int SCENE_MS = 500;

    /** 2027-01-01 00:00:00 UTC. */
    public const int RESET_UNIX = 1_798_761_600;

    /** Scene ids of the contract example, in order, and the pauses before each (Intro | brake brake | counterweight ×2 | Outro). */
    public const array EXAMPLE_SCENES = ['s001', 's002', 's003', 's004', 's005', 's006'];

    public const array EXAMPLE_PAUSES = [0, 700, 300, 700, 300, 700];

    public static function price(string $validFrom = '2026-12-01', string $unitPrice = '0.165000'): ProviderPrice
    {
        return ProviderPrice::factory()->create([
            'provider' => 'elevenlabs',
            'sku' => 'tts-credit',
            'unit_type' => '1k credits',
            'unit_price_usd' => $unitPrice,
            'valid_from' => $validFrom,
        ]);
    }

    /**
     * Revision 1 of the contract example on a new channel whose voice uses `$model`.
     *
     * @param  array<string, mixed>  $channel  channel attributes
     */
    public static function revision(string $model = 'eleven_multilingual_v2', array $channel = []): ScriptRevision
    {
        $voice = Voice::factory()->create([
            'provider_voice_id' => 'voice_real',
            'model_id' => $model,
            'language' => 'en-US',
            'settings' => ['stability' => 0.5],
        ]);

        $channel = Channel::factory()->create(['voice_id' => $voice->getKey(), ...$channel]);
        $script = Script::factory()->create(['channel_id' => $channel->getKey(), 'title' => 'Why elevators almost never fall']);

        return ScriptRevision::factory()->create(['script_id' => $script->getKey()]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function subscription(int $used = 1_000, int $limit = 600_000, ?int $resetUnix = self::RESET_UNIX): array
    {
        return array_filter([
            'character_count' => $used,
            'character_limit' => $limit,
            'next_character_count_reset_unix' => $resetUnix,
            'tier' => 'pro',
            'status' => 'active',
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Successful with-timestamps response: 0.5 s of PCM and an alignment matching the text sent.
     */
    public static function ttsSuccess(Request $request, string $requestId): mixed
    {
        $characters = mb_str_split((string) $request['text']);
        $starts = array_map(static fn (int $i): float => round($i * 0.003, 3), array_keys($characters));

        return Http::response([
            'audio_base64' => base64_encode(str_repeat(pack('v', 1000), 22_050)),
            'alignment' => [
                'characters' => $characters,
                'character_start_times_seconds' => $starts,
                'character_end_times_seconds' => array_map(static fn (float $s): float => $s + 0.003, $starts),
            ],
            'normalized_alignment' => null,
        ], 200, ['request-id' => $requestId]);
    }

    /**
     * Fakes the subscription and with-timestamps endpoints. Default TTS: success with request ids `req-1`, `req-2`…
     *
     * @param  (Closure(Request, int): mixed)|null  $tts  receives the request and its 1-based number
     * @param  (Closure(): mixed)|null  $subscription
     */
    public static function fakeApi(?Closure $tts = null, ?Closure $subscription = null): void
    {
        $count = 0;
        $tts ??= static fn (Request $request, int $number): mixed => self::ttsSuccess($request, "req-{$number}");
        $subscription ??= static fn (): mixed => Http::response(self::subscription());

        Http::fake([
            'api.elevenlabs.io/v1/user/subscription' => static fn (): mixed => $subscription(),
            'api.elevenlabs.io/v1/text-to-speech/*' => static function (Request $request) use (&$count, $tts): mixed {
                $count++;

                return $tts($request, $count);
            },
        ]);
    }

    /**
     * With-timestamps requests sent so far.
     *
     * @return list<Request>
     */
    public static function ttsRequests(): array
    {
        return array_values(array_map(
            static fn (array $pair): Request => $pair[0],
            array_filter(
                Http::recorded()->all(),
                static fn (array $pair): bool => str_contains($pair[0]->url(), '/v1/text-to-speech/'),
            ),
        ));
    }
}
