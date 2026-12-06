<?php

declare(strict_types=1);

namespace App\Filament\Actions;

use App\Domain\Animations\AnimationInUseException;
use App\Models\Animation;
use Filament\Actions\DeleteAction;

/**
 * Soft delete of an animation that turns the refusal of {@see AnimationInUseException} (a video still in production
 * uses it) into a failure notification with the reason, instead of an error page.
 */
final class DeleteAnimationAction extends DeleteAction
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->using(function (Animation $record): bool {
            try {
                return (bool) $record->delete();
            } catch (AnimationInUseException $exception) {
                $this->failureNotificationBody($exception->getMessage());

                return false;
            }
        });

        $this->failureNotificationTitle('Não foi possível excluir a animação');
    }
}
