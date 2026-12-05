<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\ProviderPrice;
use App\Models\ScriptRevision;
use App\Models\Video;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Records and a fake ElevenLabs Music API for the music tests (T13). Never calls the real API.
 */
final class MusicFakes
{
    /** Default track: 150 000 ms × 900 credits per minute. */
    public const int CREDITS = 2_250;

    /** 2 250 credits × 0.165 / 1 000, rounded half-up to 4 decimals. */
    public const string COST = '0.3713';

    public static function price(string $validFrom = '2026-12-01', string $unitPrice = '0.165000'): ProviderPrice
    {
        return ProviderPrice::factory()->create([
            'provider' => 'elevenlabs',
            'sku' => 'music-credit',
            'unit_type' => '1k credits',
            'unit_price_usd' => $unitPrice,
            'valid_from' => $validFrom,
        ]);
    }

    /**
     * Fake MP3 bytes (ID3 tag, then MPEG frame headers; 12 KB+, above the client's 10 KB floor), different per `$seed`.
     */
    public static function mp3(string $seed = 'track'): string
    {
        return "ID3\x04\x00\x00\x00\x00\x00\x00".hash('sha256', $seed, true).str_repeat("\xFF\xFB\x90\x00", 3_000);
    }

    public static function success(string $requestId, ?string $bytes = null): mixed
    {
        return Http::response($bytes ?? self::mp3($requestId), 200, ['Content-Type' => 'audio/mpeg', 'request-id' => $requestId]);
    }

    /**
     * Fakes the subscription and music endpoints. Default music: success with request ids `mreq-1`, `mreq-2`…
     *
     * @param  (Closure(Request, int): mixed)|null  $music  receives the request and its 1-based number
     * @param  (Closure(): mixed)|null  $subscription
     */
    public static function fakeApi(?Closure $music = null, ?Closure $subscription = null): void
    {
        $count = 0;
        $music ??= static fn (Request $request, int $number): mixed => self::success("mreq-{$number}");
        $subscription ??= static fn (): mixed => Http::response(AudioFakes::subscription());

        Http::fake([
            'api.elevenlabs.io/v1/user/subscription' => static fn (): mixed => $subscription(),
            'api.elevenlabs.io/v1/music*' => static function (Request $request) use (&$count, $music): mixed {
                $count++;

                return $music($request, $count);
            },
        ]);
    }

    /**
     * Music requests sent so far.
     *
     * @return list<Request>
     */
    public static function musicRequests(): array
    {
        return array_values(array_map(
            static fn (array $pair): Request => $pair[0],
            array_filter(Http::recorded()->all(), static fn (array $pair): bool => str_contains($pair[0]->url(), '/v1/music')),
        ));
    }

    /**
     * A producing long video of `$revision` (a new revision of the contract example when null).
     */
    public static function video(?ScriptRevision $revision = null): Video
    {
        return Video::factory()->producing()->create([
            'script_revision_id' => ($revision ?? AudioFakes::revision())->getKey(),
        ]);
    }

    /**
     * Another revision of the same script (same channel), with the same `music`.
     */
    public static function nextRevision(ScriptRevision $revision): ScriptRevision
    {
        $copy = $revision->replicate()->fill([
            'revision' => $revision->revision + 1,
            'checksum' => hash('sha256', $revision->checksum.'+1'),
        ]);
        $copy->save();

        return $copy;
    }
}
