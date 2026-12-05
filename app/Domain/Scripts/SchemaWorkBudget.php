<?php

declare(strict_types=1);

namespace App\Domain\Scripts;

use Closure;
use Opis\JsonSchema\Helper;
use stdClass;

/**
 * Counts the work Opis does to validate the actual `visual.params` against a template schema, before Opis
 * runs (decisions 47, 62 and 65). The importer gives every scene the work left for the whole import.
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
 * Work units: every schema application costs 1. When a schema object is applied to a value, the work that
 * grows with the data or the schema also costs:
 * - on an object: the keys of `properties`, `dependentSchemas` and `dependentRequired` (Opis loops over each
 *   map), the names in `required`, every name listed in `dependentRequired`, and properties × patterns of
 *   `patternProperties` (`PatternPropertiesKeyword` runs every pattern on every property, matching or not);
 * - a loop over the data: 1 per property or item visited. The properties of an object are visited only when
 *   the node has `patternProperties`, `additionalProperties`, `unevaluatedProperties` or `propertyNames`
 *   (with only `properties`, the schema's keys are looked up instead); the items of a list only when the node
 *   has an items keyword, and only the leading ones with just `prefixItems` or `items` as a list;
 * - `uniqueItems: true` on a list of n items: n·(n−1)/2 (`UniqueItemsKeyword` compares every pair);
 * - `enum`: its number of entries; `const`: 1.
 *
 * Not counted, accepted risks (decision 65):
 * - regex backtracking in `pattern` and `patternProperties`: the importer lowers `pcre.backtrack_limit` while
 *   template params are validated, so each match is bounded; a `pattern` that hits the limit makes the value
 *   invalid (Opis treats the failed `preg_match` as no match) and a `patternProperties` entry does not apply;
 * - format checks, and the size of the values `uniqueItems`/`enum`/`const` compare (each comparison costs 1
 *   whatever the depth of the values; the upload size bounds them).
 *
 * The count is an upper bound of Opis' work: it never stops early where Opis might (`anyOf` after a match,
 * `if` choosing one branch, `uniqueItems` at the first duplicate, `unevaluated*` after other keywords evaluated
 * a property), counts every candidate of an ambiguous reference, and memoizes nothing about the data (the
 * {@see SchemaDocument} only memoizes what depends on the schema). It stops as soon as it passes the budget,
 * before multiplying anything large. The class keeps no state between calls.
 */
final class SchemaWorkBudget
{
    /**
     * Work units needed to validate `$data` (decoded with objects) against `$schema`, counting the root
     * application; null as soon as they would pass `$remaining`.
     */
    public function workUsed(object|bool $schema, mixed $data, int $remaining): ?int
    {
        return $this->workUsedIn(new SchemaDocument($schema), $data, $remaining);
    }

    /**
     * Same as {@see self::workUsed()}, reading the schema through a document shared by several calls (the
     * importer builds one per template per import).
     */
    public function workUsedIn(SchemaDocument $document, mixed $data, int $remaining): ?int
    {
        // One below PHP_INT_MAX, so `$limit + 1` never overflows.
        $limit = min($remaining, PHP_INT_MAX - 1);
        if ($limit < 1) {
            return null;
        }

        $used = 1;
        // Two parallel stacks instead of a list of pairs: with a budget of a million units, the pending
        // applications would otherwise take a few hundred MB.
        /** @var list<string> $pendingPointers */
        $pendingPointers = [''];
        /** @var list<mixed> $pendingValues */
        $pendingValues = [$data];

        $charge = static function (int $units) use (&$used, $limit): bool {
            if ($units > $limit - $used) {
                return false;
            }

            $used += $units;

            return true;
        };

        $apply = static function (string $pointer, mixed $value) use (&$pendingPointers, &$pendingValues, $charge): bool {
            if (! $charge(1)) {
                return false;
            }

            $pendingPointers[] = $pointer;
            $pendingValues[] = $value;

            return true;
        };

        $matches = static function (string $pattern, string $name) use ($document): bool {
            // A pattern Opis rejects, or a regex error, counts as a match: it keeps the count an upper bound.
            return ! $document->isValidPattern($pattern) || preg_match(Helper::patternToRegex($pattern), $name) !== 0;
        };

        while ($pendingPointers !== []) {
            $pointer = array_pop($pendingPointers);
            $value = array_pop($pendingValues);

            $node = $document->node($pointer);
            if ($node === null) {
                continue;
            }

            if (! $this->chargeKeywords($node, $value, $charge, $limit)) {
                return null;
            }

            $refTargets = [];
            if ($node->hasRef) {
                $targets = $document->refTargets($pointer, $node->ref);
                $refTargets = is_array($targets) ? $targets : [];
            }

            if (! $this->expand($node, $refTargets, $value, $apply, $charge, $matches)) {
                return null;
            }
        }

        return $used;
    }

    /**
     * Charges the keywords of `$node` whose cost grows with the data or the schema; false when the budget runs out.
     *
     * @param  Closure(int): bool  $charge
     */
    private function chargeKeywords(SchemaNode $node, mixed $value, Closure $charge, int $limit): bool
    {
        $costs = [$node->enumSize, $node->hasConst ? 1 : 0];

        if ($value instanceof stdClass) {
            $costs[] = $node->objectKeyCount;
            $costs[] = $node->requiredCount;
            $costs[] = $node->dependentRequiredCount;

            if ($node->patternProperties !== []) {
                $costs[] = self::cappedProduct(count(get_object_vars($value)), count($node->patternProperties), $limit);
            }
        } elseif (is_array($value) && $node->uniqueItems) {
            $costs[] = self::cappedPairs(count($value), $limit);
        }

        foreach ($costs as $cost) {
            if ($cost > 0 && ! $charge($cost)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Applies every subschema of `$node` that Opis may apply to `$value`; false as soon as the budget runs out.
     *
     * @param  list<string>  $refTargets
     * @param  Closure(string, mixed): bool  $apply
     * @param  Closure(int): bool  $charge
     * @param  Closure(string, string): bool  $matches
     */
    private function expand(SchemaNode $node, array $refTargets, mixed $value, Closure $apply, Closure $charge, Closure $matches): bool
    {
        foreach ([...$refTargets, ...$node->sameValue] as $target) {
            if (! $apply($target, $value)) {
                return false;
            }
        }

        if ($value instanceof stdClass) {
            return $this->expandObject($node, $value, $apply, $charge, $matches);
        }

        if (is_array($value)) {
            return $this->expandList($node, $value, $apply, $charge);
        }

        return true;
    }

    /**
     * @param  Closure(string, mixed): bool  $apply
     * @param  Closure(int): bool  $charge
     * @param  Closure(string, string): bool  $matches
     */
    private function expandObject(SchemaNode $node, stdClass $value, Closure $apply, Closure $charge, Closure $matches): bool
    {
        // The keys of `dependentSchemas` were charged with the node (objectKeyCount).
        foreach ($node->dependent as $name => $targets) {
            if (! property_exists($value, (string) $name)) {
                continue;
            }

            foreach ($targets as $target) {
                if (! $apply($target, $value)) {
                    return false;
                }
            }
        }

        if (! $node->loopsOverProperties()) {
            // PropertiesKeyword looks up each of the schema's keys (charged with the node) in the data.
            foreach ($node->properties as $name => $target) {
                $name = (string) $name;
                if (property_exists($value, $name) && ! $apply($target, $value->{$name})) {
                    return false;
                }
            }

            return true;
        }

        $properties = get_object_vars($value);
        if (! $charge(count($properties))) {
            return false;
        }

        foreach ($properties as $name => $propertyValue) {
            $name = (string) $name;
            $targets = [];

            if (isset($node->properties[$name])) {
                $targets[] = $node->properties[$name];
            }

            foreach ($node->patternProperties as $pattern => $target) {
                if ($matches((string) $pattern, $name)) {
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
     * @param  array<mixed>  $items  a JSON list (keys 0…n−1)
     * @param  Closure(string, mixed): bool  $apply
     * @param  Closure(int): bool  $charge
     */
    private function expandList(SchemaNode $node, array $items, Closure $apply, Closure $charge): bool
    {
        $visit = $node->itemsToVisit(count($items));
        if ($visit === 0) {
            return true;
        }

        if (! $charge($visit)) {
            return false;
        }

        for ($index = 0; $index < $visit; $index++) {
            $item = $items[$index] ?? null;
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
     * `$a × $b` for non-negative ints, or `$cap + 1` when the product passes `$cap` (checked before multiplying).
     */
    private static function cappedProduct(int $a, int $b, int $cap): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }

        return $a > intdiv($cap, $b) ? $cap + 1 : min($a * $b, $cap + 1);
    }

    /**
     * Pairs among `$n` items, n·(n−1)/2, or `$cap + 1` when they pass `$cap`.
     */
    private static function cappedPairs(int $n, int $cap): int
    {
        if ($n < 2) {
            return 0;
        }

        // Halve the even factor first, so the product is exact and never larger than needed.
        return $n % 2 === 0
            ? self::cappedProduct(intdiv($n, 2), $n - 1, $cap)
            : self::cappedProduct($n, intdiv($n - 1, 2), $cap);
    }
}
