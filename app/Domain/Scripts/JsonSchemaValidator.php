<?php

declare(strict_types=1);

namespace App\Domain\Scripts;

use Closure;
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Exceptions\SchemaException;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\SchemaLoader;
use Opis\JsonSchema\Schemas\ExceptionSchema;
use Throwable;

/**
 * Validates decoded JSON (objects as stdClass, never associative arrays) against a JSON Schema with
 * draft 2020-12 semantics and format assertions on, and translates every failure to pt_BR.
 *
 * Uses Opis' compliant mode (no Opis extensions such as `$filters` or `$data`) and a loader without resolver,
 * so a schema can never read files or URLs: only references inside the schema itself resolve.
 */
final class JsonSchemaValidator
{
    private const int MAX_ERRORS = 1000;

    /**
     * Friendly descriptions of the patterns used by the script contract and the seeded templates.
     *
     * @var array<string, string>
     */
    private const array PATTERN_HINTS = [
        '^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$' => 'um UUID v7 em minúsculas',
        '^s[0-9]{3}$' => '«s» seguido de 3 dígitos (ex.: s001)',
        '^src[0-9]{2,3}$' => '«src» seguido de 2 ou 3 dígitos (ex.: src01)',
        '^sh[0-9]{2}$' => '«sh» seguido de 2 dígitos (ex.: sh01)',
        '^[a-z]{2,3}(-[A-Z]{2})?$' => 'uma tag de idioma BCP 47 (ex.: en-US)',
        '^1\.[0-9]+\.[0-9]+$' => 'uma versão 1.x.y (ex.: 1.0.0)',
        '^https?://' => 'um endereço que começa com http:// ou https://',
        '^[a-z0-9_]+$' => 'apenas letras minúsculas, números e _',
    ];

    /** @var array<string, string> */
    private const array TYPE_NAMES = [
        'string' => 'texto',
        'integer' => 'número inteiro',
        'number' => 'número',
        'boolean' => 'booleano (true/false)',
        'object' => 'objeto',
        'array' => 'lista',
        'null' => 'null',
    ];

    /** @var array<string, string> */
    private const array FORMAT_NAMES = [
        'uri' => 'uma URI válida (ex.: https://exemplo.com/pagina)',
        'date' => 'uma data válida no formato AAAA-MM-DD',
        'date-time' => 'uma data e hora ISO 8601',
        'email' => 'um e-mail válido',
    ];

    /**
     * Keywords whose sub-errors describe alternatives, not the real problem: reported as one violation.
     */
    private const array COMPOSITE_KEYWORDS = ['anyOf', 'oneOf', 'not', 'contains', 'propertyNames'];

    /**
     * @param  (Closure(): SchemaParser)|null  $newParser  builds the Opis parser of each Opis validator
     *                                                     (default `new SchemaParser`); tests pass one that
     *                                                     counts how often Opis parses a schema
     */
    public function __construct(private readonly ?Closure $newParser = null) {}

    /**
     * Pass the same `$opis` validator ({@see self::newOpisValidator()}) for every validation against the same
     * schema object: Opis caches what it parsed by object, so the schema is parsed once (decision 65).
     *
     * @return list<SchemaViolation> empty when `$data` is valid
     *
     * @throws SchemaException when the schema itself is invalid or references something that cannot be resolved
     */
    public function validate(mixed $data, object|bool $schema, ?CompliantValidator $opis = null): array
    {
        $error = ($opis ?? $this->newOpisValidator())->validate($data, $schema)->error();

        if ($error === null) {
            return [];
        }

        $violations = [];
        $this->collect($error, false, $violations);

        return $violations;
    }

    /**
     * pt_BR reason when Opis cannot parse one of `$subschemas` (pointer → subschema of `$schema`, e.g. from
     * {@see SchemaReferenceGuard::subschemas()}), or null. Only parses with the same setup as {@see self::validate()}:
     * nothing is validated, so no data is needed and no reference is followed.
     *
     * @param  array<string, object|bool>  $subschemas
     */
    public function compileProblem(object|bool $schema, array $subschemas): ?string
    {
        if (! is_object($schema)) {
            return null;
        }

        $validator = $this->newOpisValidator();
        $loader = $validator->loader();
        $pointer = '';

        try {
            // Loading the root registers every object of the document (ids, anchors), each parsed on demand.
            $loader->loadObjectSchema($schema);

            foreach ($subschemas as $pointer => $subschema) {
                if (! is_object($subschema)) {
                    continue;
                }

                // SchemaParser::parseSchema() keeps a parse error in an ExceptionSchema, which throws it when used.
                $compiled = $loader->loadObjectSchema($subschema);
                if ($compiled instanceof ExceptionSchema) {
                    $compiled->validate($validator->createContext(null));
                }
            }
        } catch (SchemaException $exception) {
            return sprintf('erro em «#%s»: %s', $pointer, rtrim($exception->getMessage(), '.'));
        } catch (Throwable $exception) {
            report($exception);

            return sprintf('o schema não pôde ser compilado (erro em «#%s»)', $pointer);
        }

        return null;
    }

    /**
     * A fresh Opis validator with this class' setup: compliant mode, draft 2020-12, formats on, no resolver.
     */
    public function newOpisValidator(): CompliantValidator
    {
        $parser = $this->newParser !== null ? ($this->newParser)() : new SchemaParser;
        $validator = new CompliantValidator(new SchemaLoader($parser, null, true), self::MAX_ERRORS, false);
        $parser->setOption('allowFormats', true);
        $parser->setOption('defaultDraft', '2020-12');

        return $validator;
    }

    /**
     * @param  list<SchemaViolation>  $violations
     */
    private function collect(ValidationError $error, bool $conditional, array &$violations): void
    {
        $subErrors = $error->subErrors();

        if ($subErrors !== [] && ! in_array($error->keyword(), self::COMPOSITE_KEYWORDS, true)) {
            $insideBranch = $conditional || in_array($error->keyword(), ['then', 'else'], true);
            foreach ($subErrors as $subError) {
                $this->collect($subError, $insideBranch, $violations);
            }

            return;
        }

        foreach ($this->translate($error, $conditional) as $violation) {
            $violations[] = $violation;
        }
    }

    /**
     * @return list<SchemaViolation>
     */
    private function translate(ValidationError $error, bool $conditional): array
    {
        $keyword = $error->keyword();
        $args = $error->args();
        $path = $this->dataPath($error);
        $value = $error->data()->value();
        $label = $this->label($path);

        if ($keyword === 'required') {
            return array_map(
                fn (mixed $property): SchemaViolation => new SchemaViolation(
                    $keyword,
                    [...$path, (string) $property],
                    sprintf('Campo obrigatório ausente: «%s».', (string) $property),
                    $conditional,
                    $value,
                ),
                array_values((array) ($args['missing'] ?? [])),
            );
        }

        if ($keyword === 'additionalProperties' || $keyword === 'unevaluatedProperties'
            || ($keyword === 'properties' && isset($args['property']))) {
            $properties = array_values((array) ($args['properties'] ?? $args['property'] ?? []));
            $hint = $path === [] ? ' Campos extras na raiz precisam do prefixo x-.' : '';

            return array_map(
                fn (mixed $property): SchemaViolation => new SchemaViolation(
                    'additionalProperties',
                    [...$path, (string) $property],
                    sprintf('Campo não permitido: «%s».%s', (string) $property, $hint),
                    $conditional,
                ),
                $properties,
            );
        }

        if ($keyword === 'uniqueItems') {
            $indexes = array_values((array) ($args['indexes'] ?? [0, 0]));

            return [new SchemaViolation(
                $keyword,
                [...$path, (int) ($indexes[1] ?? 0)],
                sprintf(
                    '%s tem itens repetidos: %s aparece nos índices %d e %d.',
                    $label,
                    $this->describe($args['duplicate'] ?? null),
                    (int) ($indexes[0] ?? 0),
                    (int) ($indexes[1] ?? 0),
                ),
                $conditional,
                $args['duplicate'] ?? null,
            )];
        }

        return [new SchemaViolation(
            $keyword,
            $path,
            $this->message($error, $label, $value),
            $conditional,
            $value,
        )];
    }

    private function message(ValidationError $error, string $label, mixed $value): string
    {
        $args = $error->args();
        $schema = $error->schema()->info()->data();
        $received = $this->describe($value);

        return match ($error->keyword()) {
            'type' => sprintf(
                '%s deve ser %s (recebido: %s).',
                $label,
                implode(' ou ', array_map($this->typeName(...), (array) ($args['expected'] ?? []))),
                $this->typeName($args['type'] ?? null),
            ),
            'pattern' => sprintf(
                '%s tem formato inválido: esperado %s (recebido: %s).',
                $label,
                self::PATTERN_HINTS[(string) ($args['pattern'] ?? '')] ?? sprintf('o padrão %s', (string) ($args['pattern'] ?? '')),
                $received,
            ),
            'enum' => sprintf(
                '%s tem valor não permitido (%s). Valores aceitos: %s.',
                $label,
                $received,
                implode(', ', array_map($this->describe(...), is_object($schema) ? (array) ($schema->enum ?? []) : [])),
            ),
            'const' => sprintf(
                '%s deve ser %s (recebido: %s).',
                $label,
                $this->describe(is_object($schema) ? ($schema->const ?? null) : null),
                $received,
            ),
            'format' => sprintf(
                '%s deve ser %s (recebido: %s).',
                $label,
                self::FORMAT_NAMES[(string) ($args['format'] ?? '')] ?? sprintf('no formato «%s»', (string) ($args['format'] ?? '')),
                $received,
            ),
            'minLength' => (int) ($args['min'] ?? 0) === 1
                ? sprintf('%s não pode ficar vazio.', $label)
                : sprintf('%s deve ter pelo menos %d caracteres (tem %d).', $label, (int) ($args['min'] ?? 0), (int) ($args['length'] ?? 0)),
            'maxLength' => sprintf('%s deve ter no máximo %d caracteres (tem %d).', $label, (int) ($args['max'] ?? 0), (int) ($args['length'] ?? 0)),
            'minimum' => sprintf('%s deve ser maior ou igual a %s (recebido: %s).', $label, $this->limit($args['min'] ?? null), $received),
            'maximum' => sprintf('%s deve ser menor ou igual a %s (recebido: %s).', $label, $this->limit($args['max'] ?? null), $received),
            'exclusiveMinimum' => sprintf('%s deve ser maior que %s (recebido: %s).', $label, $this->limit($args['min'] ?? null), $received),
            'exclusiveMaximum' => sprintf('%s deve ser menor que %s (recebido: %s).', $label, $this->limit($args['max'] ?? null), $received),
            'multipleOf' => sprintf('%s deve ser múltiplo de %s (recebido: %s).', $label, $this->limit($args['divisor'] ?? null), $received),
            'minItems' => sprintf('%s precisa de pelo menos %d item(ns) (tem %d).', $label, (int) ($args['min'] ?? 0), (int) ($args['count'] ?? 0)),
            'maxItems' => sprintf('%s aceita no máximo %d item(ns) (tem %d).', $label, (int) ($args['max'] ?? 0), (int) ($args['count'] ?? 0)),
            'minProperties' => sprintf('%s precisa de pelo menos %d campo(s) (tem %d).', $label, (int) ($args['min'] ?? 0), (int) ($args['count'] ?? 0)),
            'maxProperties' => sprintf('%s aceita no máximo %d campo(s) (tem %d).', $label, (int) ($args['max'] ?? 0), (int) ($args['count'] ?? 0)),
            'anyOf' => sprintf('%s não corresponde a nenhuma das opções permitidas.', $label),
            'oneOf' => sprintf('%s deve corresponder a exatamente uma das opções permitidas.', $label),
            'not' => sprintf('%s tem um valor não permitido.', $label),
            default => sprintf('%s é inválido: %s.', $label, rtrim((new ErrorFormatter)->formatErrorMessage($error), '.')),
        };
    }

    /**
     * @return list<string|int>
     */
    private function dataPath(ValidationError $error): array
    {
        return array_values(array_map(
            static fn (mixed $segment): string|int => is_int($segment) ? $segment : (string) $segment,
            $error->data()->fullPath(),
        ));
    }

    /**
     * Name of the value at `$path` for messages: the last property name plus trailing indexes, e.g. «tags[5]».
     *
     * @param  list<string|int>  $path
     */
    private function label(array $path): string
    {
        $suffix = '';

        for ($index = count($path) - 1; $index >= 0; $index--) {
            $segment = $path[$index];
            if (is_int($segment)) {
                $suffix = "[{$segment}]".$suffix;

                continue;
            }

            return sprintf('«%s%s»', $segment, $suffix);
        }

        return $suffix === '' ? 'O documento' : sprintf('O item %s', $suffix);
    }

    private function typeName(mixed $type): string
    {
        return self::TYPE_NAMES[(string) (is_scalar($type) ? $type : '')] ?? (is_scalar($type) ? (string) $type : '?');
    }

    /**
     * A numeric limit from the schema. Opis keeps limits as floats, so 180 arrives as 180.0.
     */
    private function limit(mixed $value): string
    {
        if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
            return (string) (int) $value;
        }

        return $this->describe($value);
    }

    /**
     * Short human representation of a JSON value.
     */
    private function describe(mixed $value): string
    {
        return match (true) {
            is_string($value) => sprintf('"%s"', mb_strlen($value) > 60 ? mb_substr($value, 0, 57).'...' : $value),
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => (string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION),
            $value === null => 'null',
            is_array($value) => 'uma lista',
            default => 'um objeto',
        };
    }
}
