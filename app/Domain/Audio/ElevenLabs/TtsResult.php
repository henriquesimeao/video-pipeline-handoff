<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

use App\Domain\Audio\Wav;

/**
 * Result of one with-timestamps call.
 *
 * `pcm` is raw 16-bit little-endian mono PCM at 44 100 Hz (`pcm_44100`, decision 53); wrap it with
 * {@see Wav::fromPcm16Mono()} to store it. `requestId` (header `request-id`) feeds
 * `previous_request_ids` of the next scene when the model supports stitching (decision 51).
 * `billedCharacters` is the length of the text sent (audio tags included); `billedCredits` is what ElevenLabs
 * charges for it, ceil(characters × the model's `credits_per_char`) (decision 64; it is what `cost_ledger` records).
 */
final readonly class TtsResult
{
    public const int SAMPLE_RATE = 44_100;

    public function __construct(
        public string $pcm,
        public ?Alignment $alignment,
        public ?Alignment $normalizedAlignment,
        public ?string $requestId,
        public int $billedCharacters,
        public int $billedCredits,
        public int $durationMs,
    ) {}

    /**
     * Duration of 16-bit mono PCM at 44 100 Hz, rounded to the nearest millisecond.
     */
    public static function pcmDurationMs(string $pcm): int
    {
        $samples = intdiv(strlen($pcm), 2);

        return intdiv($samples * 1000 + intdiv(self::SAMPLE_RATE, 2), self::SAMPLE_RATE);
    }
}
