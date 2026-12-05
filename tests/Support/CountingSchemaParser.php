<?php

declare(strict_types=1);

namespace Tests\Support;

use Opis\JsonSchema\Info\SchemaInfo;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\Schema;

/**
 * Opis parser that counts how many schema objects it parses, to check the importer compiles each template
 * once per import (decision 65). Bind it with `new JsonSchemaValidator(fn () => new CountingSchemaParser($counter))`.
 */
final class CountingSchemaParser extends SchemaParser
{
    public function __construct(private readonly ParseCounter $counter)
    {
        parent::__construct();
    }

    public function parseSchema(SchemaInfo $info): Schema
    {
        $this->counter->roots[] = (string) ($info->root() ?? $info->id() ?? '');

        return parent::parseSchema($info);
    }
}
