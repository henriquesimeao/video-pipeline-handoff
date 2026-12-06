<?php

declare(strict_types=1);

namespace App\Filament\Resources\Animations\Pages;

use App\Domain\Animations\AnimationFileException;
use App\Domain\Animations\AnimationLibrary;
use App\Filament\Resources\Animations\AnimationResource;
use App\Filament\Resources\Animations\Schemas\AnimationForm;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Creates the animation through {@see AnimationLibrary}: the file is read there, and a file that is not an acceptable
 * animation comes back as an error on the upload field. The temporary upload is removed on every path.
 */
final class CreateAnimation extends CreateRecord
{
    protected static string $resource = AnimationResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $upload = AnimationForm::uploadedFile($data['file'] ?? null);
        unset($data['file']);

        try {
            if ($upload === null) {
                throw ValidationException::withMessages(['data.file' => 'Envie o arquivo da animação.']);
            }

            try {
                return app(AnimationLibrary::class)->create($data, (string) $upload->getRealPath());
            } catch (AnimationFileException $exception) {
                throw ValidationException::withMessages(['data.file' => $exception->getMessage()]);
            }
        } finally {
            $upload?->delete();
        }
    }
}
