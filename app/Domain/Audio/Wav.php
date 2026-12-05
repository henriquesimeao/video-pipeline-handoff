<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use InvalidArgumentException;
use RuntimeException;

/**
 * Minimal RIFF/WAVE (PCM) writer and reader (decision 53: audio stored as WAV/PCM 44.1 kHz; decision 61: done in PHP).
 *
 * Only uncompressed PCM (`audio_format` 1) is read; unknown chunks (LIST, etc.) are skipped. A data chunk that
 * declares more bytes than the file has is read up to the end of the file, and a trailing partial frame is dropped.
 *
 * @phpstan-type WavFormat array{channels: int, sample_rate: int, bits_per_sample: int, block_align: int}
 */
final class Wav
{
    private const int HEADER_BYTES = 44;

    /** RIFF sizes are unsigned 32-bit. */
    private const int MAX_DATA_BYTES = 0xFFFFFFFF - (self::HEADER_BYTES - 8);

    private const int COPY_CHUNK_BYTES = 1_048_576;

    /**
     * WAV file around raw 16-bit little-endian mono PCM.
     *
     * @throws InvalidArgumentException when the PCM has an odd number of bytes or the rate is not positive
     */
    public static function fromPcm16Mono(string $pcm, int $sampleRate = 44_100): string
    {
        if (strlen($pcm) % 2 !== 0) {
            throw new InvalidArgumentException('16-bit PCM must have an even number of bytes.');
        }

        return self::build(['channels' => 1, 'sample_rate' => $sampleRate, 'bits_per_sample' => 16], $pcm);
    }

    /**
     * Duration of the audio data, rounded to the nearest millisecond.
     *
     * @throws InvalidArgumentException when the file is not a PCM WAV
     */
    public static function durationMs(string $wav): int
    {
        ['format' => $format, 'data' => $data] = self::parse($wav);

        return self::framesToMs(intdiv(strlen($data), $format['block_align']), $format['sample_rate']);
    }

    /**
     * Joins WAV files of the same format, inserting `$silencesMsBefore[i]` milliseconds of silence before file i
     * (e.g. 0 before the first scene, 300 between scenes, 700 on a section change; decision 55).
     * Builds the whole result in memory: for a full narration use {@see concatToFile()}.
     *
     * @param  list<string>  $wavs
     * @param  list<int>  $silencesMsBefore  one entry per file, ≥ 0
     *
     * @throws InvalidArgumentException when the lists are empty or of different sizes, a silence is negative,
     *                                  or the files do not share channels, sample rate and bit depth
     */
    public static function concat(array $wavs, array $silencesMsBefore): string
    {
        self::assertLists($wavs, $silencesMsBefore);

        $format = null;
        $pcm = '';

        foreach ($wavs as $index => $wav) {
            $parsed = self::parse($wav);
            $format ??= $parsed['format'];
            self::assertSameFormat($format, $parsed['format'], $index);

            $pcm .= str_repeat("\0", self::silenceFrames($silencesMsBefore[$index], $format, $index) * $format['block_align'])
                .$parsed['data'];
        }

        /** @var WavFormat $format */
        return self::build($format, $pcm);
    }

    /**
     * Same as {@see concat()}, streaming from files to a file in constant memory (a 40-minute narration is
     * ~212 MB of PCM). The header is written with the final sizes; data is copied in 1 MB chunks. The target is
     * written to a temporary file next to it and renamed when complete, so a failure never leaves a partial
     * file; its directory is created when missing.
     *
     * @param  list<string>  $wavPaths  local filesystem paths (e.g. `Storage::disk('local')->path(...)`)
     * @param  list<int>  $silencesMsBefore  one entry per file, ≥ 0
     * @return int duration of the result in milliseconds
     *
     * @throws InvalidArgumentException same cases as {@see concat()}, plus an unreadable input file or a result
     *                                  larger than a WAV can hold (4 GiB)
     * @throws RuntimeException when the target cannot be written
     */
    public static function concatToFile(array $wavPaths, array $silencesMsBefore, string $targetPath): int
    {
        self::assertLists($wavPaths, $silencesMsBefore);

        $format = null;
        $inputs = [];
        $totalBytes = 0;

        foreach ($wavPaths as $index => $path) {
            $input = self::inspectFile($path);
            $format ??= $input['format'];
            self::assertSameFormat($format, $input['format'], $index);

            $silenceBytes = self::silenceFrames($silencesMsBefore[$index], $format, $index) * $format['block_align'];
            $inputs[] = ['path' => $path, 'offset' => $input['offset'], 'bytes' => $input['bytes'], 'silence' => $silenceBytes];
            $totalBytes += $silenceBytes + $input['bytes'];

            if ($totalBytes > self::MAX_DATA_BYTES) {
                throw new InvalidArgumentException('The joined audio is larger than a WAV file can hold (4 GiB).');
            }
        }

        /** @var WavFormat $format */
        $directory = dirname($targetPath);
        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Cannot create the directory of {$targetPath}.");
        }

        $temporary = $targetPath.'.tmp-'.bin2hex(random_bytes(6));
        $out = @fopen($temporary, 'wb');
        if ($out === false) {
            throw new RuntimeException("Cannot write {$targetPath}.");
        }

        try {
            self::write($out, self::header($format, $totalBytes));
            $silenceChunk = str_repeat("\0", self::COPY_CHUNK_BYTES);

            foreach ($inputs as $input) {
                for ($left = $input['silence']; $left > 0; $left -= self::COPY_CHUNK_BYTES) {
                    self::write($out, $left >= self::COPY_CHUNK_BYTES ? $silenceChunk : substr($silenceChunk, 0, $left));
                }

                self::copyData($input['path'], $input['offset'], $input['bytes'], $out);
            }

            if (! fclose($out)) {
                throw new RuntimeException("Cannot write {$targetPath}.");
            }
            $out = null;

            if (! @rename($temporary, $targetPath)) {
                throw new RuntimeException("Cannot write {$targetPath}.");
            }
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        return self::framesToMs(intdiv($totalBytes, $format['block_align']), $format['sample_rate']);
    }

    /**
     * @param  list<string>  $items
     * @param  list<int>  $silencesMsBefore
     */
    private static function assertLists(array $items, array $silencesMsBefore): void
    {
        if ($items === [] || count($items) !== count($silencesMsBefore)) {
            throw new InvalidArgumentException('concat needs at least one WAV and one silence per WAV.');
        }
    }

    /**
     * @param  WavFormat  $first
     * @param  WavFormat  $other
     */
    private static function assertSameFormat(array $first, array $other, int $index): void
    {
        if ($other['channels'] !== $first['channels']
            || $other['sample_rate'] !== $first['sample_rate']
            || $other['bits_per_sample'] !== $first['bits_per_sample']) {
            throw new InvalidArgumentException("WAV {$index} has a different format from the first one.");
        }
    }

    /**
     * @param  WavFormat  $format
     */
    private static function silenceFrames(int $silenceMs, array $format, int $index): int
    {
        if ($silenceMs < 0) {
            throw new InvalidArgumentException("Silence before WAV {$index} is negative.");
        }

        return intdiv($silenceMs * $format['sample_rate'] + 500, 1000);
    }

    private static function framesToMs(int $frames, int $sampleRate): int
    {
        return intdiv($frames * 1000 + intdiv($sampleRate, 2), $sampleRate);
    }

    /**
     * @param  array{channels: int, sample_rate: int, bits_per_sample: int}  $format
     */
    private static function build(array $format, string $pcm): string
    {
        return self::header($format, strlen($pcm)).$pcm;
    }

    /**
     * @param  array{channels: int, sample_rate: int, bits_per_sample: int}  $format
     */
    private static function header(array $format, int $dataBytes): string
    {
        if ($format['sample_rate'] <= 0) {
            throw new InvalidArgumentException('Sample rate must be positive.');
        }

        $blockAlign = $format['channels'] * intdiv($format['bits_per_sample'], 8);
        $byteRate = $format['sample_rate'] * $blockAlign;

        return 'RIFF'.pack('V', self::HEADER_BYTES - 8 + $dataBytes).'WAVE'
            .'fmt '.pack('VvvVVvv', 16, 1, $format['channels'], $format['sample_rate'], $byteRate, $blockAlign, $format['bits_per_sample'])
            .'data'.pack('V', $dataBytes);
    }

    /**
     * @return array{format: WavFormat, data: string}
     */
    private static function parse(string $wav): array
    {
        if (strlen($wav) < 12 || substr($wav, 0, 4) !== 'RIFF' || substr($wav, 8, 4) !== 'WAVE') {
            throw new InvalidArgumentException('Not a RIFF/WAVE file.');
        }

        $format = null;
        $offset = 12;
        $length = strlen($wav);

        while ($offset + 8 <= $length) {
            $id = substr($wav, $offset, 4);
            $size = self::uint32(substr($wav, $offset + 4, 4));
            $body = $offset + 8;

            if ($id === 'fmt ') {
                $format = self::parseFmt($size, substr($wav, $body, 16));
            } elseif ($id === 'data') {
                if ($format === null) {
                    throw new InvalidArgumentException('data chunk before fmt chunk.');
                }

                $bytes = self::usableBytes($size, $length - $body, $format);

                return ['format' => $format, 'data' => substr($wav, $body, $bytes)];
            }

            $offset = $body + $size + ($size % 2);
        }

        throw new InvalidArgumentException('WAV without fmt or data chunk.');
    }

    /**
     * Format, data offset and usable data length of a WAV file, reading only its chunk headers.
     *
     * @return array{format: WavFormat, offset: int, bytes: int}
     */
    private static function inspectFile(string $path): array
    {
        $handle = is_file($path) ? @fopen($path, 'rb') : false;
        if ($handle === false) {
            throw new InvalidArgumentException("Cannot read WAV file {$path}.");
        }

        try {
            $length = (int) (fstat($handle)['size'] ?? 0);
            $riff = (string) fread($handle, 12);

            if (strlen($riff) < 12 || substr($riff, 0, 4) !== 'RIFF' || substr($riff, 8, 4) !== 'WAVE') {
                throw new InvalidArgumentException("Not a RIFF/WAVE file: {$path}.");
            }

            $format = null;
            $offset = 12;

            while ($offset + 8 <= $length) {
                fseek($handle, $offset);
                $chunk = (string) fread($handle, 8);
                $id = substr($chunk, 0, 4);
                $size = self::uint32(substr($chunk, 4, 4));
                $body = $offset + 8;

                if ($id === 'fmt ') {
                    $format = self::parseFmt($size, (string) fread($handle, 16));
                } elseif ($id === 'data') {
                    if ($format === null) {
                        throw new InvalidArgumentException("data chunk before fmt chunk: {$path}.");
                    }

                    return ['format' => $format, 'offset' => $body, 'bytes' => self::usableBytes($size, $length - $body, $format)];
                }

                $offset = $body + $size + ($size % 2);
            }

            throw new InvalidArgumentException("WAV without fmt or data chunk: {$path}.");
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $out
     */
    private static function copyData(string $path, int $offset, int $bytes, $out): void
    {
        $in = @fopen($path, 'rb');
        if ($in === false) {
            throw new InvalidArgumentException("Cannot read WAV file {$path}.");
        }

        try {
            fseek($in, $offset);

            for ($left = $bytes; $left > 0; $left -= self::COPY_CHUNK_BYTES) {
                $chunk = fread($in, min(self::COPY_CHUNK_BYTES, $left));
                if ($chunk === false || $chunk === '') {
                    throw new InvalidArgumentException("WAV file {$path} changed while it was being joined.");
                }

                self::write($out, $chunk);
            }
        } finally {
            fclose($in);
        }
    }

    /**
     * @param  resource  $out
     */
    private static function write($out, string $bytes): void
    {
        if (fwrite($out, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Cannot write the joined WAV (disk full?).');
        }
    }

    /**
     * @return WavFormat
     */
    private static function parseFmt(int $size, string $body): array
    {
        if ($size < 16 || strlen($body) < 16) {
            throw new InvalidArgumentException('Truncated fmt chunk.');
        }

        /** @var array{audio_format: int, channels: int, sample_rate: int, byte_rate: int, block_align: int, bits_per_sample: int} $fmt */
        $fmt = unpack('vaudio_format/vchannels/Vsample_rate/Vbyte_rate/vblock_align/vbits_per_sample', $body);

        if ($fmt['audio_format'] !== 1 || $fmt['channels'] < 1 || $fmt['sample_rate'] < 1
            || $fmt['bits_per_sample'] % 8 !== 0 || $fmt['bits_per_sample'] < 8
            || $fmt['block_align'] !== $fmt['channels'] * intdiv($fmt['bits_per_sample'], 8)) {
            throw new InvalidArgumentException('Only uncompressed PCM WAV is supported.');
        }

        return [
            'channels' => $fmt['channels'],
            'sample_rate' => $fmt['sample_rate'],
            'bits_per_sample' => $fmt['bits_per_sample'],
            'block_align' => $fmt['block_align'],
        ];
    }

    /**
     * Declared data size capped at what the file holds, without a trailing partial frame.
     *
     * @param  WavFormat  $format
     */
    private static function usableBytes(int $declared, int $available, array $format): int
    {
        $bytes = max(0, min($declared, $available));

        return $bytes - $bytes % $format['block_align'];
    }

    private static function uint32(string $bytes): int
    {
        /** @var array{1: int} $value */
        $value = unpack('V', $bytes);

        return $value[1];
    }
}
