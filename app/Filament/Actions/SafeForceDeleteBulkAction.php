<?php

declare(strict_types=1);

namespace App\Filament\Actions;

use Filament\Actions\ForceDeleteBulkAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;

/**
 * Bulk force delete that deletes the selected records one by one and keeps those still referenced by other records
 * (MySQL 1451; foreign keys are `restrictOnDelete()`, deleted records included), instead of failing the whole batch.
 * Notifies how many were deleted and how many were kept (review L3).
 */
final class SafeForceDeleteBulkAction extends ForceDeleteBulkAction
{
    /**
     * MySQL error 1451: "Cannot delete or update a parent row: a foreign key constraint fails".
     */
    private const int MYSQL_ROW_IS_REFERENCED = 1451;

    protected function setUp(): void
    {
        parent::setUp();

        // Records are deleted one by one, so each foreign key violation affects only its own record.
        $this->fetchSelectedRecords();

        $this->using(static function (SafeForceDeleteBulkAction $action, iterable $records): void {
            foreach ($records as $record) {
                if (! $record instanceof Model) {
                    continue;
                }

                try {
                    if (! $record->forceDelete()) {
                        $action->reportBulkProcessingFailure();
                    }
                } catch (QueryException $exception) {
                    if (($exception->errorInfo[1] ?? null) !== self::MYSQL_ROW_IS_REFERENCED) {
                        throw $exception;
                    }

                    $action->reportBulkProcessingFailure();
                }
            }
        });

        $this->failureNotificationTitle(
            static fn (int $successCount, int $failureCount): string => self::keptMessage($successCount, $failureCount),
        );

        // The title already says everything; without this Filament appends its generic "could not be deleted" text.
        $this->missingBulkProcessingFailureNotificationMessage(null);
    }

    /**
     * "N excluídos permanentemente; M mantidos porque ainda estão em uso (inclusive por registros excluídos)."
     */
    public static function keptMessage(int $deleted, int $kept): string
    {
        $deletedText = $deleted === 1 ? '1 excluído permanentemente' : "{$deleted} excluídos permanentemente";
        $keptText = $kept === 1
            ? '1 mantido porque ainda está em uso'
            : "{$kept} mantidos porque ainda estão em uso";

        return "{$deletedText}; {$keptText} (inclusive por registros excluídos).";
    }
}
