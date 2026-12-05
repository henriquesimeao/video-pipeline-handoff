<?php

declare(strict_types=1);

namespace App\Domain\Scripts;

use Opis\JsonSchema\CompliantValidator;

/**
 * A template `params_schema` prepared once per import (decision 65): the decoded schema read through one
 * {@see SchemaDocument} (shared by the reference guard and every scene's work budget) and one Opis validator,
 * which parses the schema the first time and reuses it for every scene (Opis caches parsed schemas by object).
 *
 * Never kept across imports: a template edited between two imports is read again.
 */
final readonly class CompiledTemplateSchema
{
    public function __construct(
        public SchemaDocument $document,
        public CompliantValidator $opis,
    ) {}

    public function schema(): object|bool
    {
        return $this->document->schema();
    }
}
