<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

use App\Domain\Audio\Wav;

/**
 * Result of one with-timestamps call.
 *
 * `pcm` is raw 16-bit little-endian mono PCM at `sampleRate` Hz: 44 100 in production (`pcm_44100`, decision 53);
 * the voice spike may ask for a lower rate on the free plan (decision 66). Wrap it with
 * {@see Wav::fromPcm16Mono()} at that same rate to store it. `requestId` (header `request-id`) feeds
 * `previous_request_ids` of the next scene when the model supports stitching (decision 51).
 * `billedCharacters` is the length of the text sent (audio tags included); `billedCredits` is what ElevenLabs
 * charges for it, ceil(characters × the model's `credits_per_char`) (decision 64; it is what `cost_ledger` records).
 */
final readonly class TtsResult
{
    /** Production sample rate (decision 53). */
    public const int SAMPLE_RATE = 44_100;

    /** Sample rate of test videos (decision 93): `pcm_24000`, available below the Pro plan. */
    public const int TEST_SAMPLE_RATE = 24_000;

    public function __construct(
        public string $pcm,
        public ?Alignment $alignment,
        public ?Alignment $normalizedAlignment,
        public ?string $requestId,
        public int $billedCharacters,
        public int $billedCredits,
        public int $durationMs,
        public int $sampleRate = self::SAMPLE_RATE,
    ) {}

    /**
     * Duration of 16-bit mono PCM at `$sampleRate` Hz (default 44 100), rounded to the nearest millisecond.
     */
    public static function pcmDurationMs(string $pcm, int $sampleRate = self::SAMPLE_RATE): int
    {
        $samples = intdiv(strlen($pcm), 2);

        return intdiv($samples * 1000 + intdiv($sampleRate, 2), $sampleRate);
    }
}
