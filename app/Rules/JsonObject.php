<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The value is JSON text whose top-level value is an object (`{...}`), not a list, scalar or `null`.
 */
final class JsonObject implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! json_validate($value)) {
            $fail('O campo :attribute deve conter um JSON válido.');

            return;
        }

        if (! is_object(json_decode($value))) {
            $fail('O campo :attribute deve ser um objeto JSON (entre chaves { }).');
        }
    }
}
