<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;
use Illuminate\Database\Eloquent\Model;

/**
 * Thrown when code tries to change or remove a record that must never change once created
 * (script revisions, provider prices, cost ledger entries, budget and provider quota approvals; decision 41).
 */
final class ImmutableRecordException extends DomainException
{
    public static function cannotUpdate(Model $record): self
    {
        return new self(sprintf(
            '%s %s is immutable and cannot be updated.',
            class_basename($record),
            (string) $record->getKey(),
        ));
    }

    public static function cannotDelete(Model $record): self
    {
        return new self(sprintf(
            '%s %s is immutable and cannot be deleted.',
            class_basename($record),
            (string) $record->getKey(),
        ));
    }
}
