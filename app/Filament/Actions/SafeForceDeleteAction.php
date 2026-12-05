<?php

declare(strict_types=1);

namespace App\Filament\Actions;

use Filament\Actions\ForceDeleteAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;

/**
 * Force delete that turns a foreign key violation (the record is still referenced, e.g. a voice used by a channel,
 * deleted channels included) into a failure notification instead of an error page. Foreign keys are
 * `restrictOnDelete()`, so the database keeps the record.
 */
final class SafeForceDeleteAction extends ForceDeleteAction
{
    /**
     * MySQL error 1451: "Cannot delete or update a parent row: a foreign key constraint fails".
     */
    private const int MYSQL_ROW_IS_REFERENCED = 1451;

    protected function setUp(): void
    {
        parent::setUp();

        $this->using(static function (Model $record): bool {
            try {
                return (bool) $record->forceDelete();
            } catch (QueryException $exception) {
                if (($exception->errorInfo[1] ?? null) !== self::MYSQL_ROW_IS_REFERENCED) {
                    throw $exception;
                }

                return false;
            }
        });

        $this->failureNotificationTitle('Não foi possível excluir permanentemente');

        $this->failureNotificationBody(
            'Este registro ainda é usado por outros cadastros (inclusive excluídos). Ele continua na lista de excluídos.',
        );
    }
}
