<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Uniqueness that also counts soft-deleted rows (decision 39: deleted records keep their slug, voice or key reserved),
 * with a separate message telling the user to restore the deleted record.
 *
 * `$scope` must already include trashed rows (`Model::withTrashed()`) and any extra condition (e.g. the channel of a
 * template). The record being edited is ignored.
 */
final readonly class UniqueIncludingTrashed implements ValidationRule
{
    /**
     * @param  Builder<covariant Model>  $scope
     */
    public function __construct(
        private Builder $scope,
        private string $column,
        private ?Model $ignore,
        private string $message,
        private string $trashedMessage,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (blank($value)) {
            return;
        }

        $query = (clone $this->scope)->where($this->column, $value);

        if ($this->ignore?->exists) {
            $query->whereKeyNot($this->ignore->getKey());
        }

        $conflict = $query->first();

        if ($conflict === null) {
            return;
        }

        $isTrashed = method_exists($conflict, 'trashed') && $conflict->trashed() === true;

        $fail($isTrashed ? $this->trashedMessage : $this->message);
    }
}
