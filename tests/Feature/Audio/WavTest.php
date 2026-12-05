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

/**
 * WAV header for `$dataBytes` bytes of PCM with any channel count / bit depth (and optional `fmt ` extension).
 */
function wavHeader(int $dataBytes, int $channels = 1, int $rate = 44_100, int $bits = 16, int $fmtSize = 16, int $audioFormat = 1): string
{
    $block = $channels * intdiv($bits, 8);
    $fmt = pack('vvVVvv', $audioFormat, $channels, $rate, $rate * $block, $block, $bits).str_repeat("\0", $fmtSize - 16);

    return 'RIFF'.pack('V', 4 + 8 + $fmtSize + 8 + $dataBytes).'WAVE'.'fmt '.pack('V', $fmtSize).$fmt.'data'.pack('V', $dataBytes);
}

/**
 * Temporary directory for file-based tests (removed after each test).
 */
function wavTempDir(): string
{
    $dir = sys_get_temp_dir().'/wav-test-'.bin2hex(random_bytes(4));
    mkdir($dir);

    return $dir;
}

function removeDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }

    rmdir($dir);
}

afterEach(function (): void {
    if (isset($this->wavDir)) {
        removeDir($this->wavDir);
    }
});

it('reads a fmt chunk with an extension, stereo and 8-bit audio', function (): void {
    expect(Wav::durationMs(wavHeader(4 * 22_050, channels: 2, fmtSize: 18).str_repeat("\1", 4 * 22_050)))->toBe(500)
        ->and(Wav::durationMs(wavHeader(8_000, rate: 8_000, bits: 8).str_repeat("\x80", 8_000)))->toBe(1000);
});

it('reads a data chunk declared larger than the file and drops a trailing partial frame', function (): void {
    $truncated = wavHeader(1_000_000).pcmSamples(441)."\x01";

    expect(Wav::durationMs($truncated))->toBe(10);

    $joined = Wav::concat([$truncated], [0]);
    expect(strlen($joined))->toBe(44 + 882);
});

it('refuses non-PCM, truncated fmt and data before fmt', function (string $wav, string $message): void {
    expect(fn () => Wav::durationMs($wav))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'IEEE float' => [wavHeader(4, bits: 32, audioFormat: 3)."\0\0\0\0", 'Only uncompressed PCM'],
    'inconsistent block align' => ['RIFF'.pack('V', 36).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 44_100, 88_200, 4, 16).'data'.pack('V', 0), 'Only uncompressed PCM'],
    'truncated fmt' => ['RIFF'.pack('V', 16).'WAVEfmt '.pack('V', 16).'abcd', 'Truncated fmt'],
    'fmt smaller than 16' => ['RIFF'.pack('V', 32).'WAVEfmt '.pack('V', 12).str_repeat("\0", 12).'data'.pack('V', 0), 'Truncated fmt'],
    'data before fmt' => ['RIFF'.pack('V', 12).'WAVEdata'.pack('V', 0), 'data chunk before fmt'],
    'no data chunk' => [substr(wavHeader(0), 0, 36), 'without fmt or data'],
]);

it('refuses to concatenate a different channel count', function (): void {
    $mono = Wav::fromPcm16Mono(pcmSamples(4));
    $stereo = wavHeader(8, channels: 2).str_repeat("\0", 8);

    expect(fn () => Wav::concat([$mono, $stereo], [0, 0]))->toThrow(InvalidArgumentException::class, 'WAV 1 has a different format');
});

it('streams the same bytes as concat() into a file and returns the duration', function (): void {
    $this->wavDir = wavTempDir();
    $wavs = [
        Wav::fromPcm16Mono(pcmSamples(4_410, 1000)),
        // LIST chunk with an odd size before data, and a declared size larger than the file.
        substr(wavHeader(1_000_000), 0, 36).'LIST'.pack('V', 3).'abc'."\0".'data'.pack('V', 1_000_000).pcmSamples(2_205, 2000)."\x07",
        Wav::fromPcm16Mono(pcmSamples(1, 3000)),
    ];
    $paths = [];
    foreach ($wavs as $index => $wav) {
        file_put_contents($paths[] = "{$this->wavDir}/{$index}.wav", $wav);
    }
    $target = "{$this->wavDir}/videos/abc/narration.wav";

    $durationMs = Wav::concatToFile($paths, [0, 300, 700], $target);

    $expected = Wav::concat($wavs, [0, 300, 700]);
    expect(file_get_contents($target))->toBe($expected)
        ->and($durationMs)->toBe(Wav::durationMs($expected))
        ->and($durationMs)->toBe(100 + 300 + 50 + 700)
        ->and(glob("{$this->wavDir}/videos/abc/*.tmp-*"))->toBe([]);
});

it('streams silence longer than one copy chunk', function (): void {
    $this->wavDir = wavTempDir();
    file_put_contents($path = "{$this->wavDir}/a.wav", Wav::fromPcm16Mono(pcmSamples(10)));

    $durationMs = Wav::concatToFile([$path], [15_000], $target = "{$this->wavDir}/out.wav");

    expect($durationMs)->toBe(15_000)
        ->and(filesize($target))->toBe(44 + 661_500 * 2 + 20)
        ->and(file_get_contents($target))->toBe(Wav::concat([(string) file_get_contents($path)], [15_000]));
});

it('replaces an existing target file', function (): void {
    $this->wavDir = wavTempDir();
    file_put_contents($path = "{$this->wavDir}/a.wav", Wav::fromPcm16Mono(pcmSamples(441)));
    file_put_contents($target = "{$this->wavDir}/out.wav", 'old content');

    Wav::concatToFile([$path], [0], $target);

    expect(Wav::durationMs((string) file_get_contents($target)))->toBe(10);
});

it('refuses bad inputs to concatToFile and leaves no file behind', function (Closure $arguments, string $message): void {
    $this->wavDir = wavTempDir();
    file_put_contents("{$this->wavDir}/mono.wav", Wav::fromPcm16Mono(pcmSamples(100)));
    file_put_contents("{$this->wavDir}/other-rate.wav", Wav::fromPcm16Mono(pcmSamples(100), 22_050));
    file_put_contents("{$this->wavDir}/text.wav", 'not a wav');
    [$paths, $silences] = $arguments($this->wavDir);

    expect(fn () => Wav::concatToFile($paths, $silences, "{$this->wavDir}/out/narration.wav"))
        ->toThrow(InvalidArgumentException::class, $message);

    expect(file_exists("{$this->wavDir}/out"))->toBeFalse();
})->with([
    'empty' => [fn (string $dir): array => [[], []], 'at least one WAV'],
    'mismatched lists' => [fn (string $dir): array => [["{$dir}/mono.wav"], [0, 0]], 'at least one WAV'],
    'missing file' => [fn (string $dir): array => [["{$dir}/mono.wav", "{$dir}/missing.wav"], [0, 300]], 'Cannot read WAV file'],
    'not a wav' => [fn (string $dir): array => [["{$dir}/text.wav"], [0]], 'Not a RIFF/WAVE file'],
    'different format' => [fn (string $dir): array => [["{$dir}/mono.wav", "{$dir}/other-rate.wav"], [0, 300]], 'WAV 1 has a different format'],
    'negative silence' => [fn (string $dir): array => [["{$dir}/mono.wav"], [-1]], 'negative'],
]);

it('joins a 40-minute narration in constant memory', function (): void {
    $this->wavDir = wavTempDir();
    $minute = pcmSamples(44_100 * 60, 1234);
    $paths = [];
    $silences = [];

    // 40 scenes of one minute each (≈ 212 MB of PCM in total), written without holding them in memory.
    for ($i = 0; $i < 40; $i++) {
        file_put_contents($paths[] = "{$this->wavDir}/s{$i}.wav", wavHeader(strlen($minute)).$minute);
        $silences[] = $i === 0 ? 0 : 300;
    }
    unset($minute);

    $target = "{$this->wavDir}/narration.wav";
    $before = memory_get_usage();
    memory_reset_peak_usage();

    $durationMs = Wav::concatToFile($paths, $silences, $target);

    $peakDelta = memory_get_peak_usage() - $before;
    $dataBytes = 40 * 44_100 * 60 * 2 + 39 * 13_230 * 2;
    $header = (string) file_get_contents($target, false, null, 0, 44);

    expect($peakDelta)->toBeLessThan(32 * 1024 * 1024)
        ->and($durationMs)->toBe(40 * 60_000 + 39 * 300)
        ->and(filesize($target))->toBe(44 + $dataBytes)
        ->and(unpack('V', substr($header, 4, 4))[1])->toBe(36 + $dataBytes)
        ->and(unpack('V', substr($header, 40, 4))[1])->toBe($dataBytes)
        ->and(file_get_contents($target, false, null, 44 + 44_100 * 60 * 2, 8))->toBe(str_repeat("\0", 8));
});
