<?php

declare(strict_types=1);

namespace App\Domain\Scripts;

use Closure;
use Opis\JsonSchema\Helper;
use stdClass;

/**
 * Counts the schema applications Opis makes to validate the actual `visual.params` against a template schema,
 * before Opis runs (decision 47).
 *
 * A schema without same-value cycles ({@see SchemaReferenceGuard}) can still apply itself several times per
 * level of the data, e.g. `allOf` with two `items: {"$ref": "#/$defs/n"}` over 30 nested arrays is 2³⁰
 * applications. This walk follows the schema graph together with the data, using the keywords Opis evaluates
 * (see {@see SchemaDocument} for the draft rules): on the same value `$ref`, `allOf`, `anyOf`, `oneOf`, `not`,
 * `if`/`then`/`else`, `dependentSchemas`; on parts of the value `properties`, `patternProperties`,
 * `additionalProperties`, `propertyNames`, `unevaluatedProperties`, `prefixItems`, `items`, `additionalItems`,
 * `contains`, `unevaluatedItems`. `contentSchema` is not counted: Opis only applies it in drafts 06/07, which
 * do not have that keyword.
 *
 * The count is an upper bound of Opis' work: it never stops early where Opis might (`anyOf` after a match,
 * `if` choosing one branch, `unevaluated*` after other keywords evaluated a property), counts every candidate
 * of an ambiguous reference, and memoizes nothing about the data. It stops as soon as it passes the limit.
 */
final class SchemaWorkBudget
{
    /** @var array<string, bool> pattern → whether Opis accepts it */
    private array $validPatterns = [];

    /**
     * Applications needed to validate `$data` (decoded with objects) against `$schema`, counting the root;
     * `$limit + 1` as soon as the count passes `$limit`.
     */
    public function applications(object|bool $schema, mixed $data, int $limit): int
    {
        $document = new SchemaDocument($schema);
        /** @var array<string, list<string>> $refTargets */
        $refTargets = [];
        $count = 1;
        /** @var list<array{string, mixed}> $pending */
        $pending = [['', $data]];

        $apply = static function (string $pointer, mixed $value) use (&$count, &$pending, $limit): bool {
            $pending[] = [$pointer, $value];

            return ++$count <= $limit;
        };

        while ($pending !== [] && $count <= $limit) {
            [$pointer, $value] = array_pop($pending);

            $node = $document->node($pointer);
            if ($node === null) {
                continue;
            }

            if ($node->hasRef && ! isset($refTargets[$pointer])) {
                $targets = $document->refTargets($pointer, $node->ref);
                $refTargets[$pointer] = is_array($targets) ? $targets : [];
            }

            if (! $this->expand($node, $refTargets[$pointer] ?? [], $value, $apply)) {
                break;
            }
        }

        return min($count, $limit + 1);
    }

    /**
     * Applies every subschema of `$node` that Opis may apply to `$value`; false as soon as the limit is passed.
     *
     * @param  list<string>  $refTargets
     * @param  Closure(string, mixed): bool  $apply
     */
    private function expand(SchemaNode $node, array $refTargets, mixed $value, Closure $apply): bool
    {
        foreach ([...$refTargets, ...$node->sameValue] as $target) {
            if (! $apply($target, $value)) {
                return false;
            }
        }

        if ($value instanceof stdClass) {
            return $this->expandObject($node, get_object_vars($value), $value, $apply);
        }

        if (is_array($value)) {
            return $this->expandList($node, array_values($value), $apply);
        }

        return true;
    }

    /**
     * @param  array<int|string, mixed>  $properties
     * @param  Closure(string, mixed): bool  $apply
     */
    private function expandObject(SchemaNode $node, array $properties, stdClass $value, Closure $apply): bool
    {
        foreach ($node->dependent as $name => $targets) {
            if (! array_key_exists($name, $properties)) {
                continue;
            }

            foreach ($targets as $target) {
                if (! $apply($target, $value)) {
                    return false;
                }
            }
        }

        foreach ($properties as $name => $propertyValue) {
            $name = (string) $name;
            $targets = [];

            if (isset($node->properties[$name])) {
                $targets[] = $node->properties[$name];
            }

            foreach ($node->patternProperties as $pattern => $target) {
                if ($this->matches((string) $pattern, $name)) {
                    $targets[] = $target;
                }
            }

            // AdditionalPropertiesKeyword: only the properties no `properties`/`patternProperties` entry checked.
            if ($targets === [] && $node->additionalProperties !== null) {
                $targets[] = $node->additionalProperties;
            }

            if ($node->unevaluatedProperties !== null) {
                $targets[] = $node->unevaluatedProperties;
            }

            foreach ($targets as $target) {
                if (! $apply($target, $propertyValue)) {
                    return false;
                }
            }

            // PropertyNamesKeyword validates the name itself.
            if ($node->propertyNames !== null && ! $apply($node->propertyNames, $name)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<mixed>  $items
     * @param  Closure(string, mixed): bool  $apply
     */
    private function expandList(SchemaNode $node, array $items, Closure $apply): bool
    {
        foreach ($items as $index => $item) {
            $targets = array_filter([
                $node->prefixItems[$index] ?? null,
                $node->tupleItems[$index] ?? null,
                $index >= $node->itemsStart ? $node->items : null,
                $index >= $node->additionalItemsStart ? $node->additionalItems : null,
                $node->contains,
                $node->unevaluatedItems,
            ], is_string(...));

            foreach ($targets as $target) {
                if (! $apply($target, $item)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether a `patternProperties` entry applies to `$name`, as `PatternPropertiesKeyword` decides it. A pattern
     * Opis rejects, or a regex error, counts as a match: it keeps the count an upper bound.
     */
    private function matches(string $pattern, string $name): bool
    {
        $valid = $this->validPatterns[$pattern] ??= Helper::isValidPattern($pattern);

        return ! $valid || preg_match(Helper::patternToRegex($pattern), $name) !== 0;
    }
}
