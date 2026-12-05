<?php

declare(strict_types=1);

namespace App\Domain\Scripts;

use App\Models\Script;
use App\Models\ScriptRevision;

/**
 * Outcome of {@see ScriptImporter::import()}.
 *
 * On success `script` and `revision` are the persisted records and `errors` is empty.
 * On failure nothing was persisted: `script` and `revision` are null and `errors` lists every problem found
 * in the stage that failed.
 */
final readonly class ImportResult
{
    /**
     * @param  list<ImportIssue>  $errors
     * @param  list<ImportIssue>  $warnings
     */
    public function __construct(
        public bool $ok,
        public ?Script $script,
        public ?ScriptRevision $revision,
        public array $errors,
        public array $warnings,
    ) {}

    /**
     * @param  list<ImportIssue>  $warnings
     */
    public static function succeeded(Script $script, ScriptRevision $revision, array $warnings): self
    {
        return new self(true, $script, $revision, [], $warnings);
    }

    /**
     * @param  list<ImportIssue>  $errors
     */
    public static function failed(array $errors): self
    {
        return new self(false, null, null, $errors, []);
    }
}
