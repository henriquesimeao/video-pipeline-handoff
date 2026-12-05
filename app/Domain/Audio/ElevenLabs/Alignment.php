<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

/**
 * Character-level timing returned by the with-timestamps endpoint (`alignment` or `normalized_alignment`).
 *
 * The three lists have the same length: `characters[i]` is spoken from `startTimesSeconds[i]` to
 * `endTimesSeconds[i]`, in seconds from the start of that request's audio. `alignment` follows the text sent
 * (audio tags included); `normalized_alignment` follows the text after ElevenLabs' normalization (numbers spelled
 * out, etc.), so its characters may differ from the input.
 */
final readonly class Alignment
{
    /**
     * @param  list<string>  $characters
     * @param  list<float>  $startTimesSeconds
     * @param  list<float>  $endTimesSeconds
     */
    public function __construct(
        public array $characters,
        public array $startTimesSeconds,
        public array $endTimesSeconds,
    ) {}

    /**
     * Builds the object from the API's JSON object; null when it is absent, null or malformed
     * (missing lists, lengths that differ, non-string characters, non-numeric times).
     */
    public static function fromApi(mixed $data): ?self
    {
        if (! is_array($data)) {
            return null;
        }

        $characters = $data['characters'] ?? null;
        $starts = $data['character_start_times_seconds'] ?? null;
        $ends = $data['character_end_times_seconds'] ?? null;

        if (! is_array($characters) || ! is_array($starts) || ! is_array($ends)
            || ! array_is_list($characters) || ! array_is_list($starts) || ! array_is_list($ends)
            || count($characters) !== count($starts) || count($characters) !== count($ends)) {
            return null;
        }

        foreach ($characters as $character) {
            if (! is_string($character)) {
                return null;
            }
        }

        foreach ([...$starts, ...$ends] as $time) {
            if (! is_int($time) && ! is_float($time)) {
                return null;
            }
        }

        /** @var list<string> $characters */
        /** @var list<int|float> $starts */
        /** @var list<int|float> $ends */
        return new self(
            $characters,
            array_map(floatval(...), $starts),
            array_map(floatval(...), $ends),
        );
    }

    public function characterCount(): int
    {
        return count($this->characters);
    }

    /**
     * The aligned text (characters joined).
     */
    public function text(): string
    {
        return implode('', $this->characters);
    }

    /**
     * End of the last character, in seconds (0 when empty).
     */
    public function endSeconds(): float
    {
        return $this->endTimesSeconds === [] ? 0.0 : max($this->endTimesSeconds);
    }
}
