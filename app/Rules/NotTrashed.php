<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The selected related record (by primary key) is not soft-deleted (decision 44). Fails with `$message`, which tells
 * the user to restore it or pick another one. Unknown keys pass: existence is checked by the select's `in` rule.
 *
 * `$scope` must include trashed rows (`Model::withTrashed()`).
 */
final readonly class NotTrashed implements ValidationRule
{
    /**
     * @param  Builder<covariant Model>  $scope
     */
    public function __construct(
        private Builder $scope,
        private string $message,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        $record = (clone $this->scope)->whereKey($value)->first();

        if ($record !== null && method_exists($record, 'trashed') && $record->trashed() === true) {
            $fail($this->message);
        }
    }
}
