<?php

declare(strict_types=1);

namespace App\Filament\Resources\Scripts\Pages;

use App\Filament\Resources\Scripts\Actions\ProduceAction;
use App\Filament\Resources\Scripts\Schemas\ScriptRevisionDetails;
use App\Filament\Resources\Scripts\ScriptResource;
use App\Filament\Resources\Scripts\Support\RevisionDownload;
use App\Models\Script;
use App\Models\ScriptRevision;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Script header, revisions table and the details of one revision: the latest, or the one given by `?revision=N`.
 *
 * @extends ViewRecord<Script>
 */
final class ViewScript extends ViewRecord
{
    protected static string $resource = ScriptResource::class;

    /**
     * Revision number picked in the revisions table; empty or unknown → latest revision.
     */
    #[Url(as: 'revision')]
    public ?string $revision = null;

    private ?ScriptRevision $selectedRevision = null;

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getInfolistContentComponent(),
                $this->getRelationManagersContentComponent(),
                EmbeddedSchema::make('revisionDetails'),
            ]);
    }

    public function revisionDetails(Schema $schema): Schema
    {
        return ScriptRevisionDetails::configure($schema, $this->getSelectedRevision());
    }

    public function getSelectedRevision(): ?ScriptRevision
    {
        if ($this->selectedRevision !== null) {
            return $this->selectedRevision;
        }

        /** @var Script $script */
        $script = $this->getRecord();
        $revisions = $script->revisions();

        $selected = is_string($this->revision) && ctype_digit($this->revision)
            ? (clone $revisions)->where('revision', (int) $this->revision)->first()
            : null;

        $selected ??= $revisions->orderByDesc('revision')->first();
        $selected?->setRelation('script', $script);

        return $this->selectedRevision = $selected;
    }

    protected function getHeaderActions(): array
    {
        return [
            ProduceAction::make(fn (): ?ScriptRevision => $this->getSelectedRevision()),
            ProduceAction::testMode(fn (): ?ScriptRevision => $this->getSelectedRevision()),
            Action::make('downloadJson')
                ->label(fn (): string => sprintf('Baixar JSON (revisão %d)', $this->getSelectedRevision()->revision ?? 0))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->visible(fn (): bool => $this->getSelectedRevision() !== null)
                ->action(function (): ?StreamedResponse {
                    $revision = $this->getSelectedRevision();

                    if ($revision === null) {
                        return null;
                    }

                    $contents = RevisionDownload::contents($revision);

                    return response()->streamDownload(
                        static function () use ($contents): void {
                            echo $contents;
                        },
                        RevisionDownload::filename($revision),
                        ['Content-Type' => 'application/json; charset=UTF-8'],
                    );
                }),
        ];
    }
}
