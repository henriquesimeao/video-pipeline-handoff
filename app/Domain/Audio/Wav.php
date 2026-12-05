<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use InvalidArgumentException;

/**
 * Minimal RIFF/WAVE (PCM) writer and reader (decision 53: audio stored as WAV/PCM 44.1 kHz; decision 61: done in PHP).
 *
 * Only uncompressed PCM (`audio_format` 1) is read; unknown chunks (LIST, etc.) are skipped.
 */
final class Wav
{
    private const int HEADER_BYTES = 44;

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

        $frames = intdiv(strlen($data), $format['block_align']);

        return intdiv($frames * 1000 + intdiv($format['sample_rate'], 2), $format['sample_rate']);
    }

    /**
     * Joins WAV files of the same format, inserting `$silencesMsBefore[i]` milliseconds of silence before file i
     * (e.g. 0 before the first scene, 300 between scenes, 700 on a section change; decision 55).
     *
     * @param  list<string>  $wavs
     * @param  list<int>  $silencesMsBefore  one entry per file, ≥ 0
     *
     * @throws InvalidArgumentException when the lists are empty or of different sizes, a silence is negative,
     *                                  or the files do not share channels, sample rate and bit depth
     */
    public static function concat(array $wavs, array $silencesMsBefore): string
    {
        if ($wavs === [] || count($wavs) !== count($silencesMsBefore)) {
            throw new InvalidArgumentException('concat needs at least one WAV and one silence per WAV.');
        }

        $format = null;
        $pcm = '';

        foreach ($wavs as $index => $wav) {
            $parsed = self::parse($wav);
            $format ??= $parsed['format'];

            if ($parsed['format']['channels'] !== $format['channels']
                || $parsed['format']['sample_rate'] !== $format['sample_rate']
                || $parsed['format']['bits_per_sample'] !== $format['bits_per_sample']) {
                throw new InvalidArgumentException("WAV {$index} has a different format from the first one.");
            }

            $silenceMs = $silencesMsBefore[$index];
            if ($silenceMs < 0) {
                throw new InvalidArgumentException("Silence before WAV {$index} is negative.");
            }

            $frames = intdiv($silenceMs * $format['sample_rate'] + 500, 1000);
            $pcm .= str_repeat("\0", $frames * $format['block_align']).$parsed['data'];
        }

        return self::build($format, $pcm);
    }

    /**
     * @param  array{channels: int, sample_rate: int, bits_per_sample: int}  $format
     */
    private static function build(array $format, string $pcm): string
    {
        if ($format['sample_rate'] <= 0) {
            throw new InvalidArgumentException('Sample rate must be positive.');
        }

        $blockAlign = $format['channels'] * intdiv($format['bits_per_sample'], 8);
        $byteRate = $format['sample_rate'] * $blockAlign;
        $dataBytes = strlen($pcm);

        return 'RIFF'.pack('V', self::HEADER_BYTES - 8 + $dataBytes).'WAVE'
            .'fmt '.pack('VvvVVvv', 16, 1, $format['channels'], $format['sample_rate'], $byteRate, $blockAlign, $format['bits_per_sample'])
            .'data'.pack('V', $dataBytes)
            .$pcm;
    }

    /**
     * @return array{format: array{channels: int, sample_rate: int, bits_per_sample: int, block_align: int}, data: string}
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
            /** @var array{1: int} $size */
            $size = unpack('V', substr($wav, $offset + 4, 4));
            $size = $size[1];
            $body = $offset + 8;

            if ($id === 'fmt ') {
                if ($size < 16 || $body + 16 > $length) {
                    throw new InvalidArgumentException('Truncated fmt chunk.');
                }
                /** @var array{audio_format: int, channels: int, sample_rate: int, byte_rate: int, block_align: int, bits_per_sample: int} $fmt */
                $fmt = unpack('vaudio_format/vchannels/Vsample_rate/Vbyte_rate/vblock_align/vbits_per_sample', substr($wav, $body, 16));

                if ($fmt['audio_format'] !== 1 || $fmt['channels'] < 1 || $fmt['sample_rate'] < 1
                    || $fmt['bits_per_sample'] % 8 !== 0 || $fmt['bits_per_sample'] < 8
                    || $fmt['block_align'] !== $fmt['channels'] * intdiv($fmt['bits_per_sample'], 8)) {
                    throw new InvalidArgumentException('Only uncompressed PCM WAV is supported.');
                }

                $format = [
                    'channels' => $fmt['channels'],
                    'sample_rate' => $fmt['sample_rate'],
                    'bits_per_sample' => $fmt['bits_per_sample'],
                    'block_align' => $fmt['block_align'],
                ];
            } elseif ($id === 'data') {
                if ($format === null) {
                    throw new InvalidArgumentException('data chunk before fmt chunk.');
                }

                $data = substr($wav, $body, min($size, $length - $body));

                return ['format' => $format, 'data' => substr($data, 0, strlen($data) - strlen($data) % $format['block_align'])];
            }

            $offset = $body + $size + ($size % 2);
        }

        throw new InvalidArgumentException('WAV without fmt or data chunk.');
    }
}
