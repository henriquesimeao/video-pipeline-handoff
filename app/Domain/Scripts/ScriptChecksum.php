<?php

declare(strict_types=1);

namespace App\Domain\Scripts;

use JsonException;
use stdClass;

/**
 * Checksum of a script payload: sha256 hex of its canonical JSON (decisions 36 and 45).
 *
 * Canonical JSON: object keys sorted recursively (byte order), lists keep their order, floats with an integral
 * value become integers (`1.0` → `1`, `-0.0` → `0`, as JSON Schema treats them), encoded with
 * JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION and no whitespace.
 * Whitespace, key order and `1.0` vs `1` never change the checksum; `{}` and `[]` stay different.
 *
 * The integral-float rule matters because the `array` cast stores `1.0` as `1`: without it, the checksum of a
 * stored payload would differ from the checksum of the imported text (decision 45).
 */
final class ScriptChecksum
{
    private const int ENCODE_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /**
     * Integral floats at or beyond ±2^63 do not fit an int and stay floats (both sides of a comparison
     * decode the same value, so they still canonicalize the same way).
     */
    private const float INT_RANGE_LIMIT = 9.2233720368547758E18;

    /**
     * Checksum of a JSON document.
     *
     * @throws JsonException when `$json` is not valid JSON
     */
    public static function forJson(string $json): string
    {
        return hash('sha256', self::canonicalJson($json));
    }

    /**
     * Checksum of an already decoded payload (objects as stdClass, or associative arrays).
     *
     * Associative arrays are encoded first, so an empty PHP array counts as `[]`.
     */
    public static function forPayload(mixed $payload): string
    {
        return self::forJson(json_encode($payload, self::ENCODE_FLAGS));
    }

    /**
     * Canonical JSON text of a JSON document.
     *
     * @throws JsonException when `$json` is not valid JSON
     */
    public static function canonicalJson(string $json): string
    {
        $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);

        return json_encode(self::canonicalize($decoded), self::ENCODE_FLAGS);
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::canonicalize(...), $value);
        }

        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);

            $sorted = new stdClass;
            foreach ($properties as $name => $property) {
                $sorted->{(string) $name} = self::canonicalize($property);
            }

            return $sorted;
        }

        if (is_float($value) && floor($value) === $value && abs($value) < self::INT_RANGE_LIMIT) {
            return (int) $value;
        }

        return $value;
    }
}
