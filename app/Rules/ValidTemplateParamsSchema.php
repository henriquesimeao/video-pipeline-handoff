<?php

declare(strict_types=1);

namespace App\Rules;

use App\Domain\Scripts\JsonSchemaValidator;
use App\Domain\Scripts\SchemaReferenceGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use stdClass;

/**
 * The value is a template `params_schema` the script importer can use (decision 46): it passes the importer's
 * {@see SchemaReferenceGuard} (cycles, size, internal references only), every `$ref` points to a subschema,
 * and Opis compiles every subschema with the importer's setup.
 *
 * Text that is not a JSON object is left to {@see JsonObject}. The work budget on the actual params
 * (decision 47) needs a script, so it only runs at import.
 */
final class ValidTemplateParamsSchema implements ValidationRule
{
    public function __construct(
        private readonly SchemaReferenceGuard $guard = new SchemaReferenceGuard,
        private readonly JsonSchemaValidator $validator = new JsonSchemaValidator,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! json_validate($value)) {
            return;
        }

        // Objects, not associative arrays: `{}` must stay an object schema.
        $schema = json_decode($value);
        if (! $schema instanceof stdClass) {
            return;
        }

        $problem = $this->guard->problem($schema)
            ?? $this->guard->unresolvedReference($schema)
            ?? $this->validator->compileProblem($schema, $this->guard->subschemas($schema));

        if ($problem !== null) {
            $fail(sprintf('O schema dos parâmetros não pode ser usado: %s.', rtrim($problem, '.')));
        }
    }
}
