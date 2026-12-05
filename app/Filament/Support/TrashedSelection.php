<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Rules\NotTrashed;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Select options for a relation whose current value may point to a soft-deleted record (decision 44).
 *
 * Trashed records are never offered, except the one the edited record still points to: it is shown labelled
 * "(excluído)" so the field does not look empty, and a {@see NotTrashed} rule refuses to save it.
 */
final class TrashedSelection
{
    /**
     * `$options` plus the record `$currentKey` points to, when that record is soft-deleted.
     *
     * @template TModel of Model
     *
     * @param  array<string, string>  $options
     * @param  Builder<TModel>  $scope  query that includes trashed rows (`Model::withTrashed()`)
     * @param  Closure(TModel): string  $label
     * @return array<string, string>
     */
    public static function withCurrent(array $options, Builder $scope, ?string $currentKey, Closure $label): array
    {
        if ($currentKey === null || $currentKey === '' || array_key_exists($currentKey, $options)) {
            return $options;
        }

        $current = $scope->whereKey($currentKey)->first();

        if ($current === null || ! TrashedLabel::isTrashed($current)) {
            return $options;
        }

        $options[$currentKey] = TrashedLabel::suffix($current, $label($current));

        return $options;
    }

    /**
     * Whether `$key` points to a soft-deleted record of `$scope`.
     *
     * @param  Builder<covariant Model>  $scope  query that includes trashed rows (`Model::withTrashed()`)
     */
    public static function isTrashed(Builder $scope, mixed $key): bool
    {
        if (! is_string($key) || $key === '') {
            return false;
        }

        return TrashedLabel::isTrashed($scope->whereKey($key)->first());
    }
}
