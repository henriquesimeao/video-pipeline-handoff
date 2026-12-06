<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Characters\CharacterFolderImport;
use App\Domain\Characters\CharacterImportImage;
use App\Domain\Characters\CharacterImportPlan;
use App\Enums\CharacterKind;
use App\Models\Character;
use Illuminate\Console\Command;
use Throwable;

/**
 * Imports a `reference` character from a folder (decision 100), following the naming pattern of `docs/personagem/`:
 * `<nome>-folha-APROVADA.png`, `<nome>-oficina-2.png`, `<nome>-retrato-1x1.png`, `biblia-<nome>.md`…
 * The rules are in {@see CharacterFolderImport}.
 *
 * `--name` creates a new character (refused when a character that is not soft-deleted has that name);
 * `--character=<id>` adds images to an existing `reference` character and, when the folder has a bible, updates it.
 * Shows a summary and asks for confirmation unless `--force`. Nothing is written when the folder has an error.
 */
final class CharacterImportCommand extends Command
{
    public const string CONFIRMATION = 'Importar o personagem com estas imagens?';

    /** @var string */
    protected $signature = 'pipeline:character-import
        {folder : Folder with the images and the bible (absolute, or relative to the project root)}
        {--name= : Name of the new reference character}
        {--character= : Id of an existing reference character to update}
        {--force : Do not ask for confirmation}';

    /** @var string */
    protected $description = 'Importa um personagem por referências (folha, cenário, retratos e bíblia) de uma pasta (decisão 100)';

    public function handle(CharacterFolderImport $import): int
    {
        $directory = $this->directory((string) $this->argument('folder'));

        if ($directory === null) {
            $this->error(sprintf('Pasta não encontrada: %s', $this->argument('folder')));

            return self::FAILURE;
        }

        $name = is_string($this->option('name')) ? trim($this->option('name')) : '';
        $characterId = is_string($this->option('character')) ? trim($this->option('character')) : '';

        if (($name === '') === ($characterId === '')) {
            $this->error('Use --name=<nome> para criar um personagem ou --character=<id> para atualizar um existente (só um dos dois).');

            return self::FAILURE;
        }

        $target = null;

        if ($characterId !== '') {
            $target = $this->target($characterId);

            if ($target === null) {
                return self::FAILURE;
            }
        } elseif (($existing = Character::query()->where('name', $name)->first()) !== null) {
            $this->error(sprintf(
                'Já existe um personagem «%s» (id %s). Para acrescentar imagens ou atualizar a bíblia, use --character=%s.',
                $name,
                $existing->getKey(),
                $existing->getKey(),
            ));

            return self::FAILURE;
        }

        $plan = $import->plan($directory, $target);
        $this->summary($plan, $target, $name);

        if (! $plan->ok()) {
            $this->newLine();
            $this->error('Nada foi gravado:');
            foreach ($plan->errors as $error) {
                $this->line("  - {$error}");
            }

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm(self::CONFIRMATION)) {
            $this->info('Nada foi gravado.');

            return self::SUCCESS;
        }

        try {
            $character = $import->run($plan, $target, $name === '' ? null : $name);
        } catch (Throwable $exception) {
            report($exception);
            $this->error(sprintf('A importação falhou e nada foi gravado: %s', $exception->getMessage()));

            return self::FAILURE;
        }

        $this->newLine();
        $this->info(sprintf(
            '%s «%s» (id %s): %d imagem(ns), %s.',
            $target === null ? 'Personagem criado' : 'Personagem atualizado',
            $character->name,
            $character->getKey(),
            $character->images()->count(),
            $character->isReady() ? 'pronto (folha e cenário aprovados)' : 'ainda sem folha e cenário aprovados',
        ));

        return self::SUCCESS;
    }

    private function directory(string $folder): ?string
    {
        $path = str_starts_with($folder, DIRECTORY_SEPARATOR) ? $folder : base_path($folder);
        $real = realpath($path);

        return $real !== false && is_dir($real) ? $real : null;
    }

    private function target(string $id): ?Character
    {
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
            $this->error(sprintf('O personagem «%s» é do tipo sprites: a importação por pasta só vale para personagens por referências.', $character->name));

            return null;
        }

        return $character;
    }

    private function summary(CharacterImportPlan $plan, ?Character $target, string $name): void
    {
        $this->info(sprintf(
            '%s — pasta %s',
            $target === null ? "Novo personagem «{$name}»" : "Atualizar «{$target->name}» ({$target->getKey()})",
            $plan->directory,
        ));

        $this->table(
            ['Papel', 'Arquivo', 'Tamanho', 'Aprovada', 'Duplicatas'],
            array_map(fn (CharacterImportImage $image): array => [
                $image->role->label(),
                $image->file.($image->existingImageId !== null ? ' (já no personagem)' : ''),
                sprintf('%d×%d, %s KB', $image->info->width, $image->info->height, number_format($image->info->bytes / 1024, 0, ',', '.')),
                $image->approved ? 'sim' : 'não',
                $image->duplicates === [] ? '—' : implode(', ', $image->duplicates),
            ], $plan->images),
        );

        if ($plan->bibleFile !== null) {
            $this->line(sprintf(
                'Bíblia: %s · %d expressões/gestos (%s) · final padrão dos prompts: %s',
                $plan->bibleFile,
                count($plan->expressions),
                implode(', ', array_column($plan->expressions, 'code')) ?: '—',
                $plan->promptSuffix === null ? 'não encontrado' : mb_strlen($plan->promptSuffix).' caracteres',
            ));
        } else {
            $this->line('Bíblia: nenhuma na pasta'.($target !== null ? ' (a atual fica como está).' : '.'));
        }

        foreach ($plan->skipped as $skipped) {
            $this->warn(sprintf('Ignorado: %s (%s).', $skipped['file'], $skipped['reason']));
        }

        foreach ($plan->warnings as $warning) {
            $this->warn("Aviso: {$warning}");
        }
    }
}
