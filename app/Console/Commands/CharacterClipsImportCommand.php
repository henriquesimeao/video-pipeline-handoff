<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Characters\CharacterClipFolderImport;
use App\Domain\Characters\CharacterClipImportFile;
use App\Domain\Characters\CharacterClipImportPlan;
use App\Enums\CharacterKind;
use App\Models\Character;
use App\Models\CharacterClip;
use Illuminate\Console\Command;
use Throwable;

/**
 * Imports every video of a folder into the clip bank of a `reference` character (decision 104): label from the file
 * name and, with `--codes-from-name`, the character's codes found in the name. The rules are in
 * {@see CharacterClipFolderImport}. Each clip is probed by the render service, which must be running.
 *
 * Shows a summary and asks for confirmation unless `--force`. Nothing is written when the folder has an error, or when
 * any file fails (staged, then moved in one transaction).
 */
final class CharacterClipsImportCommand extends Command
{
    public const string CONFIRMATION = 'Importar estes clipes para o banco do personagem?';

    /** @var string */
    protected $signature = 'pipeline:character-clips-import
        {folder : Folder with the clips (absolute, or relative to the project root)}
        {--character= : Id of the reference character}
        {--codes-from-name : Codes such as E1 or G3 in the file name become the codes of the clip}
        {--force : Do not ask for confirmation}';

    /** @var string */
    protected $description = 'Importa os clipes de uma pasta para o banco de um personagem por referências (decisão 104)';

    public function handle(CharacterClipFolderImport $import): int
    {
        $directory = $this->directory((string) $this->argument('folder'));

        if ($directory === null) {
            $this->error(sprintf('Pasta não encontrada: %s', $this->argument('folder')));

            return self::FAILURE;
        }

        $character = $this->character(is_string($this->option('character')) ? trim($this->option('character')) : '');

        if ($character === null) {
            return self::FAILURE;
        }

        $plan = $import->plan($directory, $character, (bool) $this->option('codes-from-name'));
        $this->summary($plan, $character);

        if (! $plan->ok()) {
            $this->newLine();
            $this->error('Nada foi gravado:');
            foreach ($plan->errors as $error) {
                $this->line("  - {$error}");
            }

            return self::FAILURE;
        }

        if ($plan->newClips() === []) {
            $this->info('Nenhum clipe novo nesta pasta: nada a importar.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm(self::CONFIRMATION)) {
            $this->info('Nada foi gravado.');

            return self::SUCCESS;
        }

        try {
            $created = $import->run($plan, $character);
        } catch (Throwable $exception) {
            report($exception);
            $this->error(sprintf('A importação falhou e nada foi gravado: %s', $exception->getMessage()));

            return self::FAILURE;
        }

        $this->newLine();
        $this->table(
            ['Clipe', 'Duração', 'Tamanho', 'Códigos'],
            array_map(static fn (CharacterClip $clip): array => [
                (string) $clip->label,
                number_format($clip->duration_ms / 1000, 2, ',', '.').' s',
                sprintf('%d×%d, %s fps, %d quadros', $clip->width, $clip->height, $clip->fps, $clip->frames),
                $clip->normalisedCodes() === [] ? '—' : implode(', ', $clip->normalisedCodes()),
            ], $created),
        );
        $this->info(sprintf(
            '%d clipe(s) importado(s) para «%s»; o banco tem %d clipe(s).',
            count($created),
            $character->name,
            $character->clips()->count(),
        ));

        return self::SUCCESS;
    }

    private function directory(string $folder): ?string
    {
        $path = str_starts_with($folder, DIRECTORY_SEPARATOR) ? $folder : base_path($folder);
        $real = realpath($path);

        return $real !== false && is_dir($real) ? $real : null;
    }

    private function character(string $id): ?Character
    {
        if ($id === '') {
            $this->error('Use --character=<id> com o id do personagem por referências.');

            return null;
        }

        $character = Character::withTrashed()->find($id);

        if ($character === null) {
            $this->error(sprintf('Personagem não encontrado: %s', $id));

            return null;
        }

        if ($character->trashed()) {
            $this->error(sprintf('O personagem «%s» foi excluído: restaure-o no painel antes de importar.', $character->name));

            return null;
        }

        if ($character->kind !== CharacterKind::Reference) {
            $this->error(sprintf('O personagem «%s» é do tipo sprites: o banco de clipes só vale para personagens por referências.', $character->name));

            return null;
        }

        return $character;
    }

    private function summary(CharacterClipImportPlan $plan, Character $character): void
    {
        $this->info(sprintf('Clipes para «%s» (%s) — pasta %s', $character->name, $character->getKey(), $plan->directory));

        $this->table(
            ['Arquivo', 'Tamanho', 'Rótulo', 'Códigos', 'Duplicatas'],
            array_map(static fn (CharacterClipImportFile $clip): array => [
                $clip->file.($clip->existingClipId !== null ? ' (já no banco)' : ''),
                number_format($clip->bytes / 1_048_576, 1, ',', '.').' MB',
                $clip->label,
                $clip->codes === [] ? '—' : implode(', ', $clip->codes),
                $clip->duplicates === [] ? '—' : implode(', ', $clip->duplicates),
            ], $plan->clips),
        );

        foreach ($plan->skipped as $skipped) {
            $this->warn(sprintf('Ignorado: %s (%s).', $skipped['file'], $skipped['reason']));
        }

        foreach ($plan->warnings as $warning) {
            $this->warn("Aviso: {$warning}");
        }
    }
}
