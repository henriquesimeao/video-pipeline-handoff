<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Channel;
use App\Models\ProviderPrice;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Voice;
use Closure;
use Database\Factories\ScriptRevisionFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use WeakReference;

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

    /** @var WeakReference<object>|null the HTTP factory the stubs were registered on */
    private static ?WeakReference $faked = null;

    /** @var (Closure(Request, int): mixed)|null */
    private static ?Closure $tts = null;

    /** @var (Closure(Request, array<string, mixed>): mixed)|null */
    private static ?Closure $subscriptionHandler = null;

    private static int $ttsCount = 0;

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
     * @param  (Closure(array<string, mixed>): array<string, mixed>)|null  $payload  changes the example payload
     */
    public static function revision(string $model = 'eleven_multilingual_v2', array $channel = [], ?Closure $payload = null): ScriptRevision
    {
        $voice = Voice::factory()->create([
            'provider_voice_id' => 'voice_real',
            'model_id' => $model,
            'language' => 'en-US',
            'settings' => ['stability' => 0.5],
        ]);

        $channel = Channel::factory()->create(['voice_id' => $voice->getKey(), ...$channel]);
        $script = Script::factory()->create(['channel_id' => $channel->getKey(), 'title' => 'Why elevators almost never fall']);

        return ScriptRevision::factory()->create(array_filter([
            'script_id' => $script->getKey(),
            'payload' => $payload === null ? null : $payload(ScriptRevisionFactory::payloadFor($script)),
        ]));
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
     * Can be called again in the same test to change the answers: `Http::fake()` keeps the first matching stub, so
     * the stubs are registered once per HTTP factory and delegate to the handlers of the latest call (whose request
     * count starts again at 1).
     *
     * @param  (Closure(Request, int): mixed)|null  $tts  receives the request and its 1-based number
     * @param  (Closure(Request, array<string, mixed>): mixed)|null  $subscription  receives the request and the HTTP
     *                                                                              options (e.g. `timeout`)
     */
    public static function fakeApi(?Closure $tts = null, ?Closure $subscription = null): void
    {
        self::$ttsCount = 0;
        self::$tts = $tts ?? static fn (Request $request, int $number): mixed => self::ttsSuccess($request, "req-{$number}");
        self::$subscriptionHandler = $subscription ?? static fn (): mixed => Http::response(self::subscription());

        $factory = Http::getFacadeRoot();
        if (self::$faked?->get() === $factory) {
            return;
        }

        self::$faked = WeakReference::create($factory);

        Http::fake([
            'api.elevenlabs.io/v1/user/subscription' => static fn (Request $request, array $options): mixed => (self::$subscriptionHandler)($request, $options),
            'api.elevenlabs.io/v1/text-to-speech/*' => static function (Request $request): mixed {
                self::$ttsCount++;

                return (self::$tts)($request, self::$ttsCount);
            },
        ]);
    }

    /**
     * Subscription requests sent so far.
     *
     * @return list<Request>
     */
    public static function subscriptionRequests(): array
    {
        return array_values(array_map(
            static fn (array $pair): Request => $pair[0],
            array_filter(
                Http::recorded()->all(),
                static fn (array $pair): bool => str_contains($pair[0]->url(), '/v1/user/subscription'),
            ),
        ));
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
