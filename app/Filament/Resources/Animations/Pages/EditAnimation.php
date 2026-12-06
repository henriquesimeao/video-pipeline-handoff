<?php

declare(strict_types=1);

namespace App\Filament\Resources\Animations\Pages;

use App\Domain\Animations\AnimationFileException;
use App\Domain\Animations\AnimationInUseException;
use App\Domain\Animations\AnimationLibrary;
use App\Filament\Actions\DeleteAnimationAction;
use App\Filament\Resources\Animations\AnimationResource;
use App\Filament\Resources\Animations\Schemas\AnimationForm;
use App\Models\Animation;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Edit page. A new file replaces the animation's file and re-reads its properties ({@see AnimationLibrary}); without
 * one only the metadata changes. A refused file, or a replacement / key / channel change of an animation that an
 * unpublished video uses, comes back as a field error. Soft delete and restore only.
 */
final class EditAnimation extends EditRecord
{
    protected static string $resource = AnimationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAnimationAction::make(),
            RestoreAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Animation $record */
        $upload = AnimationForm::uploadedFile($data['file'] ?? null);
        unset($data['file']);

        try {
            return app(AnimationLibrary::class)->update($record, $data, $upload?->getRealPath() ?: null);
        } catch (AnimationFileException $exception) {
            throw ValidationException::withMessages(['data.file' => $exception->getMessage()]);
        } catch (AnimationInUseException $exception) {
            throw ValidationException::withMessages([
                $exception->action === AnimationInUseException::REPLACE ? 'data.file' : 'data.key' => $exception->getMessage(),
            ]);
        } finally {
            $upload?->delete();
        }
    }
}
