<?php

declare(strict_types=1);

namespace App\Filament\Actions;

use Filament\Actions\ForceDeleteBulkAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * Bulk force delete that deletes the selected records one by one and keeps those still referenced by other records
 * (MySQL 1451; foreign keys are `restrictOnDelete()`, deleted records included), instead of failing the whole batch.
 * Any other error is reported (only the first, like Filament's stock action) and counted as a failure, never a 500.
 * The notification says how many were deleted, kept because in use, and not deleted because of an error.
 */
final class SafeForceDeleteBulkAction extends ForceDeleteBulkAction
{
    /**
     * MySQL error 1451: "Cannot delete or update a parent row: a foreign key constraint fails".
     */
    private const int MYSQL_ROW_IS_REFERENCED = 1451;

    private int $inUseCount = 0;

    private int $errorCount = 0;

    private bool $hasReportedError = false;

    protected function setUp(): void
    {
        parent::setUp();

        // Records are deleted one by one, so each failure affects only its own record.
        $this->fetchSelectedRecords();

        $this->using(static function (SafeForceDeleteBulkAction $action, iterable $records): void {
            $action->inUseCount = 0;
            $action->errorCount = 0;
            $action->hasReportedError = false;

            foreach ($records as $record) {
                if ($record instanceof Model) {
                    $action->forceDeleteRecord($record);
                }
            }
        });

        $this->failureNotificationTitle(
            fn (int $successCount): string => self::resultMessage($successCount, $this->inUseCount, $this->errorCount),
        );

        // The title already says everything; without this Filament appends its generic "could not be deleted" text.
        $this->missingBulkProcessingFailureNotificationMessage(null);
    }

    /**
     * Notification title, e.g. "2 excluídos permanentemente; 1 mantido porque ainda está em uso (inclusive por
     * registros excluídos)." or, when nothing was deleted, "Nada foi excluído: os 3 registros ainda estão em uso (…)."
     */
    public static function resultMessage(int $deleted, int $inUse, int $errors): string
    {
        $inUseSuffix = ' (inclusive por registros excluídos)';
        $errorSuffix = ' (detalhes no log)';

        if ($deleted === 0 && $errors === 0) {
            return $inUse === 1
                ? "Nada foi excluído: o registro ainda está em uso{$inUseSuffix}."
                : "Nada foi excluído: os {$inUse} registros ainda estão em uso{$inUseSuffix}.";
        }

        if ($deleted === 0 && $inUse === 0) {
            return $errors === 1
                ? "Nada foi excluído: erro inesperado ao excluir o registro{$errorSuffix}."
                : "Nada foi excluído: erro inesperado ao excluir os {$errors} registros{$errorSuffix}.";
        }

        $parts = [match ($deleted) {
            0 => 'Nenhum excluído permanentemente',
            1 => '1 excluído permanentemente',
            default => "{$deleted} excluídos permanentemente",
        }];

        if ($inUse > 0) {
            $parts[] = ($inUse === 1
                ? '1 mantido porque ainda está em uso'
                : "{$inUse} mantidos porque ainda estão em uso").$inUseSuffix;
        }

        if ($errors > 0) {
            $parts[] = ($errors === 1
                ? '1 não excluído por erro inesperado'
                : "{$errors} não excluídos por erro inesperado").$errorSuffix;
        }

        return implode('; ', $parts).'.';
    }

    private function forceDeleteRecord(Model $record): void
    {
        try {
            if ($record->forceDelete()) {
                return;
            }
        } catch (Throwable $exception) {
            if ($exception instanceof QueryException
                && ($exception->errorInfo[1] ?? null) === self::MYSQL_ROW_IS_REFERENCED) {
                $this->inUseCount++;
                $this->reportBulkProcessingFailure();

                return;
            }

            // Only the first unexpected error is reported, so a batch does not flood the logs.
            if (! $this->hasReportedError) {
                report($exception);
                $this->hasReportedError = true;
            }
        }

        $this->errorCount++;
        $this->reportBulkProcessingFailure();
    }
}
