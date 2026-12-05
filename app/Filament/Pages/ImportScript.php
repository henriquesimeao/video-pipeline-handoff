<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Scripts\ImportIssue;
use App\Domain\Scripts\ScriptImporter;
use App\Filament\Resources\Scripts\ScriptResource;
use App\Filament\Resources\Scripts\Support\ImportIssueGroups;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use UnitEnum;

/**
 * Imports an approved script JSON (decision 23): upload a `.json` file or paste the text, exactly one of them.
 *
 * Errors are listed on the page, grouped (general, per scene, per short), and nothing is saved. On success the
 * user goes to the script's page; warnings (decision 26) are notified and stored on the revision.
 *
 * @phpstan-import-type Issue from ImportIssueGroups
 *
 * @property-read Schema $form
 */
final class ImportScript extends Page
{
    public const int MAX_FILE_KILOBYTES = 2048;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static string|UnitEnum|null $navigationGroup = 'Roteiros';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Importar roteiro';

    protected static ?string $title = 'Importar roteiro';

    protected static ?string $slug = 'import-script';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * Errors of the last import attempt, as {@see ImportIssue::toArray()}.
     *
     * @var list<Issue>
     */
    #[Locked]
    public array $importErrors = [];

    /**
     * What the last failed attempt imported: "arquivo x.json" or "texto colado".
     */
    #[Locked]
    public ?string $importedFrom = null;

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Text::make('Primeira importação de um roteiro: sem «script_id» e com «revision»: 1. Nova revisão: envie o «script_id» '
                    .'(copie na página do roteiro) e «revision» = revisão atual + 1. Preencha só um dos campos abaixo.'),
                FileUpload::make('file')
                    ->label('Arquivo')
                    ->helperText('Arquivo .json de até 2 MB. Ele é lido e descartado; só o roteiro importado é salvo.')
                    // Read straight from Livewire's temporary upload; never stored on a disk.
                    ->storeFiles(false)
                    ->acceptedFileTypes(['application/json', 'text/json', 'text/plain'])
                    ->rule('extensions:json')
                    ->maxSize(self::MAX_FILE_KILOBYTES)
                    ->validationMessages([
                        'mimetypes' => 'Envie um arquivo .json.',
                        'extensions' => 'Envie um arquivo .json.',
                        'max' => 'O arquivo deve ter no máximo 2 MB.',
                    ]),
                Textarea::make('json')
                    ->label('Colar JSON')
                    ->rows(20)
                    ->extraInputAttributes([
                        'style' => 'font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 0.8125rem',
                        'spellcheck' => 'false',
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('import')
                    ->footer([
                        Actions::make($this->getFormActions())->key('form-actions'),
                    ]),
                Section::make(fn (): string => sprintf('A importação foi recusada: %d erro(s). Nada foi salvo.', count($this->importErrors)))
                    ->description(fn (): ?string => $this->importedFrom !== null ? "Origem: {$this->importedFrom}." : null)
                    ->icon(Heroicon::OutlinedExclamationTriangle)
                    ->iconColor('danger')
                    ->key('import-errors')
                    ->visible(fn (): bool => $this->importErrors !== [])
                    ->schema(fn (): array => $this->errorComponents()),
            ]);
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('import')
                ->label('Importar')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->submit('import'),
        ];
    }

    public function import(ScriptImporter $importer): void
    {
        $this->importErrors = [];
        $this->importedFrom = null;

        $data = $this->form->getState();
        $file = $this->uploadedFile($data['file'] ?? null);
        $text = is_string($data['json'] ?? null) ? $data['json'] : '';
        $hasText = trim($text) !== '';

        if ($file === null && ! $hasText) {
            throw ValidationException::withMessages([
                'data.file' => 'Envie um arquivo .json ou cole o JSON do roteiro.',
                'data.json' => 'Envie um arquivo .json ou cole o JSON do roteiro.',
            ]);
        }

        if ($file !== null && $hasText) {
            throw ValidationException::withMessages([
                'data.file' => 'Use só um modo: remova o arquivo ou apague o texto colado.',
                'data.json' => 'Use só um modo: remova o arquivo ou apague o texto colado.',
            ]);
        }

        if ($file !== null) {
            $json = (string) $file->get();
            $source = "arquivo {$file->getClientOriginalName()}";
            $file->delete();
            // The temporary file is gone: clear the field so the next attempt asks for the file again.
            $this->form->fill(['file' => null, 'json' => null]);
        } else {
            $json = $text;
            $source = 'texto colado';
        }

        $result = $importer->import($json);

        if (! $result->ok || $result->script === null || $result->revision === null) {
            $this->importErrors = array_map(static fn (ImportIssue $issue): array => $issue->toArray(), $result->errors);
            $this->importedFrom = $source;

            Notification::make()
                ->danger()
                ->title('Importação recusada')
                ->body(sprintf('%d erro(s) encontrados. Nada foi salvo; veja a lista na página.', count($result->errors)))
                ->send();

            return;
        }

        Notification::make()
            ->success()
            ->title(sprintf('Roteiro importado: %s — revisão %d', $result->script->title, $result->revision->revision))
            ->send();

        if ($result->warnings !== []) {
            Notification::make()
                ->warning()
                ->title(sprintf('Importado com %d aviso(s)', count($result->warnings)))
                ->body(implode("\n", array_map(
                    static fn (ImportIssue $warning): string => ImportIssueGroups::locationOf($warning).': '.$warning->message,
                    array_slice($result->warnings, 0, 5),
                )).(count($result->warnings) > 5 ? "\n…" : '')."\nA lista completa está na página do roteiro.")
                ->persistent()
                ->send();
        }

        $this->redirect(ScriptResource::getUrl('view', ['record' => $result->script]));
    }

    /**
     * One block per group (general, then scenes, then shorts); each line is the message plus the JSON path.
     *
     * @return list<Section>
     */
    private function errorComponents(): array
    {
        $sections = [];

        foreach (ImportIssueGroups::group($this->importErrors) as $group) {
            $lines = [];

            foreach ($group['issues'] as $issue) {
                $line = [Text::make($issue['message'])->color('danger')];

                if ($issue['path'] !== null) {
                    $line[] = Text::make($issue['path'])->fontFamily(FontFamily::Mono)->size(TextSize::ExtraSmall)->color('gray');
                }

                $lines[] = Group::make($line);
            }

            $sections[] = Section::make($group['label'])
                ->key('import-errors-'.md5($group['key']))
                ->compact()
                ->secondary()
                ->schema($lines);
        }

        return $sections;
    }

    private function uploadedFile(mixed $state): ?TemporaryUploadedFile
    {
        foreach (Arr::wrap($state) as $file) {
            if ($file instanceof TemporaryUploadedFile) {
                return $file;
            }
        }

        return null;
    }
}
