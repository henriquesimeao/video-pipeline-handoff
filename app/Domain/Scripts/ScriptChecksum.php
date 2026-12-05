<?php

declare(strict_types=1);

namespace App\Domain\Scripts;

use JsonException;
use stdClass;

/**
 * Checksum of a script payload: sha256 hex of its canonical JSON (decision 36).
 *
 * Canonical JSON: object keys sorted recursively (byte order), lists keep their order, encoded with
 * JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION and no whitespace.
 * Whitespace and key order of the input never change the checksum; `{}` and `[]` stay different.
 */
final class ScriptChecksum
{
    private const int ENCODE_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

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

        return json_encode(self::sortKeys($decoded), self::ENCODE_FLAGS);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::sortKeys(...), $value);
        }

        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);

            $sorted = new stdClass;
            foreach ($properties as $name => $property) {
                $sorted->{(string) $name} = self::sortKeys($property);
            }

            return $sorted;
        }

        return $value;
    }
}
