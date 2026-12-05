<?php

declare(strict_types=1);

use App\Domain\Audio\Wav;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
});

/**
 * 16-bit mono PCM of `$samples` samples with a non-zero pattern (so silence is distinguishable).
 */
function pcmSamples(int $samples, int $value = 1000): string
{
    return str_repeat(pack('v', $value), $samples);
}

it('wraps 16-bit mono PCM in a 44-byte RIFF/WAVE header', function (): void {
    $pcm = pcmSamples(441);
    $wav = Wav::fromPcm16Mono($pcm);

    expect(strlen($wav))->toBe(44 + strlen($pcm))
        ->and(substr($wav, 0, 4))->toBe('RIFF')
        ->and(unpack('V', substr($wav, 4, 4))[1])->toBe(36 + strlen($pcm))
        ->and(substr($wav, 8, 8))->toBe('WAVEfmt ')
        ->and(unpack('Vsize/vformat/vchannels/Vrate/Vbyterate/vblock/vbits', substr($wav, 16, 20)))->toBe([
            'size' => 16, 'format' => 1, 'channels' => 1, 'rate' => 44_100, 'byterate' => 88_200, 'block' => 2, 'bits' => 16,
        ])
        ->and(substr($wav, 36, 4))->toBe('data')
        ->and(unpack('V', substr($wav, 40, 4))[1])->toBe(strlen($pcm))
        ->and(substr($wav, 44))->toBe($pcm);
});

it('computes the duration from the data chunk', function (int $samples, int $rate, int $expectedMs): void {
    expect(Wav::durationMs(Wav::fromPcm16Mono(pcmSamples($samples), $rate)))->toBe($expectedMs);
})->with([
    'one second' => [44_100, 44_100, 1000],
    'half a second' => [22_050, 44_100, 500],
    'rounded to the nearest ms' => [66, 44_100, 1],
    'other rate' => [8_000, 16_000, 500],
    'empty' => [0, 44_100, 0],
]);

it('skips unknown chunks before the data chunk', function (): void {
    $wav = Wav::fromPcm16Mono(pcmSamples(22_050));
    $list = 'LIST'.pack('V', 5).'abcde'."\0";
    $withList = substr($wav, 0, 36).$list.substr($wav, 36);

    expect(Wav::durationMs($withList))->toBe(500);
});

it('refuses odd PCM and non-WAV input', function (): void {
    expect(fn () => Wav::fromPcm16Mono("\x01\x02\x03"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Wav::durationMs('not a wav file at all'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Wav::durationMs('RIFF'.pack('V', 4).'WAVE'))->toThrow(InvalidArgumentException::class);
});

it('concatenates WAVs inserting silence before each one', function (): void {
    $first = pcmSamples(4_410, 1000);
    $second = pcmSamples(4_410, 2000);

    $joined = Wav::concat([Wav::fromPcm16Mono($first), Wav::fromPcm16Mono($second)], [0, 300]);
    $silence = str_repeat("\0", 13_230 * 2);

    expect(Wav::durationMs($joined))->toBe(500)
        ->and(substr($joined, 44))->toBe($first.$silence.$second);
});

it('counts the silence before the first file too', function (): void {
    $joined = Wav::concat([Wav::fromPcm16Mono(pcmSamples(4_410))], [700]);

    expect(Wav::durationMs($joined))->toBe(800);
});

it('refuses to concatenate different formats or mismatched lists', function (): void {
    $a = Wav::fromPcm16Mono(pcmSamples(100), 44_100);
    $b = Wav::fromPcm16Mono(pcmSamples(100), 22_050);

    expect(fn () => Wav::concat([$a, $b], [0, 0]))->toThrow(InvalidArgumentException::class, 'different format')
        ->and(fn () => Wav::concat([$a, $a], [0]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Wav::concat([], []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Wav::concat([$a], [-1]))->toThrow(InvalidArgumentException::class, 'negative');
});
