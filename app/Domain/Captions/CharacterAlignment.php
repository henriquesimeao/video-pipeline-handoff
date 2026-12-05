<?php

declare(strict_types=1);

namespace App\Domain\Captions;

/**
 * Per-character timings returned by ElevenLabs (`alignment` / `normalized_alignment`), converted to milliseconds
 * (rounded). The three lists have the same length. An item of `characters` is usually one code point, but may hold
 * several (e.g. `👋🏽`).
 *
 * Times are clamped to 0…{@see self::MAX_SECONDS} instead of rejected (the words are clamped again to the scene's
 * `duration_ms`); only non-finite values (e.g. `1e400`) make the file invalid.
 */
final readonly class CharacterAlignment
{
    /**
     * Upper bound of a character time (one day), so the conversion to milliseconds always fits in an int.
     */
    public const int MAX_SECONDS = 86_400;

    /**
     * @param  list<string>  $characters
     * @param  list<int>  $startsMs
     * @param  list<int>  $endsMs
     */
    public function __construct(
        public array $characters,
        public array $startsMs,
        public array $endsMs,
    ) {}

    /**
     * Reads the ElevenLabs shape (`characters`, `character_start_times_seconds`, `character_end_times_seconds`).
     *
     * @throws InvalidSceneAlignment
     */
    public static function fromArray(mixed $value, string $field): self
    {
        if (! is_array($value)) {
            throw InvalidSceneAlignment::invalidField($field, 'an object or null');
        }

        $characters = $value['characters'] ?? null;

        if (! is_array($characters) || ! array_is_list($characters)) {
            throw InvalidSceneAlignment::invalidField("{$field}.characters", 'a list of strings');
        }

        foreach ($characters as $character) {
            if (! is_string($character)) {
                throw InvalidSceneAlignment::invalidField("{$field}.characters", 'a list of strings');
            }
        }

        /** @var list<string> $characters */
        $starts = self::times($value['character_start_times_seconds'] ?? null, "{$field}.character_start_times_seconds");
        $ends = self::times($value['character_end_times_seconds'] ?? null, "{$field}.character_end_times_seconds");

        if (count($starts) !== count($characters) || count($ends) !== count($characters)) {
            throw InvalidSceneAlignment::invalidField($field, 'three lists of the same length');
        }

        return new self($characters, $starts, $ends);
    }

    public function count(): int
    {
        return count($this->characters);
    }

    /**
     * The characters joined into one string.
     */
    public function text(): string
    {
        return implode('', $this->characters);
    }

    /**
     * @return list<int>
     *
     * @throws InvalidSceneAlignment
     */
    private static function times(mixed $value, string $field): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw InvalidSceneAlignment::invalidField($field, 'a list of numbers');
        }

        $times = [];

        foreach ($value as $seconds) {
            if (! (is_int($seconds) || is_float($seconds)) || ! is_finite((float) $seconds)) {
                throw InvalidSceneAlignment::invalidField($field, 'a list of finite numbers');
            }

            $clamped = min(max((float) $seconds, 0.0), (float) self::MAX_SECONDS);
            $times[] = (int) round($clamped * 1000);
        }

        return $times;
    }
}
