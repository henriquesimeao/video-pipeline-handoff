<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use stdClass;

/**
 * The value is JSON text whose top-level value is an object (`{...}`), not a list, scalar or `null`, and whose
 * numbers all fit a float: `1e400` decodes to INF, which cannot be stored as JSON again.
 */
final class JsonObject implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! json_validate($value)) {
            $fail('O campo :attribute deve conter um JSON válido.');

            return;
        }

        $decoded = json_decode($value);

        if (! is_object($decoded)) {
            $fail('O campo :attribute deve ser um objeto JSON (entre chaves { }).');

            return;
        }

        if (self::hasNonFiniteNumber($decoded)) {
            $fail('Número fora do intervalo suportado.');
        }
    }

    /**
     * Whether decoded JSON (objects or associative arrays) holds a number outside the float range (±INF).
     */
    public static function hasNonFiniteNumber(mixed $decoded): bool
    {
        /** @var list<mixed> $pending */
        $pending = [$decoded];

        while ($pending !== []) {
            $value = array_pop($pending);

            if (is_float($value) && ! is_finite($value)) {
                return true;
            }

            if ($value instanceof stdClass) {
                array_push($pending, ...array_values(get_object_vars($value)));
            } elseif (is_array($value)) {
                array_push($pending, ...array_values($value));
            }
        }

        return false;
    }
}
