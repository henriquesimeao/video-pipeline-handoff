<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Characters\CharacterClips;
use Illuminate\Console\Command;

/**
 * Removes the staging folders of clip uploads and imports that were left behind (a crashed request, a killed command),
 * see {@see CharacterClips::cleanStaging()}. Scheduled daily in `routes/console.php`; files younger than `--days` are
 * never touched.
 */
final class ClipsStagingCleanCommand extends Command
{
    /** @var string */
    protected $signature = 'pipeline:clips-staging-clean
        {--days=1 : Only files older than this many days are removed}';

    /** @var string */
    protected $description = 'Remove as pastas temporárias de envio de clipes deixadas para trás (decisão 104)';

    public function handle(CharacterClips $clips): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        if ($days === false) {
            $this->error('--days deve ser um número inteiro maior ou igual a 0.');

            return self::FAILURE;
        }

        $removed = $clips->cleanStaging($days * 86_400);
        $this->info(sprintf('%d arquivo(s) temporário(s) removido(s).', $removed));

        return self::SUCCESS;
    }
}
