<?php

declare(strict_types=1);

namespace App\Domain\Scripts;

use stdClass;

/**
 * Finds `$ref` cycles that would make Opis recurse forever before a template `params_schema` is used.
 *
 * Opis follows `{"$ref": "#"}` without limit and exhausts memory, a fatal error that cannot be caught. A cycle is
 * only dangerous when it applies a schema to the **same** value again (through `$ref`, `allOf`, `anyOf`, `oneOf`,
 * `not`, `if`/`then`/`else`, `dependentSchemas`). Cycles that descend into the data first (`properties`, `items`…)
 * end with the data and stay allowed, e.g. a tree `{"properties": {"children": {"items": {"$ref": "#"}}}}`.
 *
 * Only internal references can be checked, so they are the only ones accepted: `#`, `#/json/pointer` and
 * `#anchor`. Other URIs, `$dynamicRef` and `$recursiveRef` are reported as unsupported (decision 43 already
 * forbids external references). The analysis over-approximates: when a reference could resolve to more than one
 * place (nested `$id`), every candidate is followed.
 */
final class SchemaReferenceGuard
{
    /** Keywords with one subschema applied to the same value. */
    private const array SAME_VALUE_SCHEMA = ['not', 'if', 'then', 'else'];

    /** Keywords with a list of subschemas applied to the same value. */
    private const array SAME_VALUE_LIST = ['allOf', 'anyOf', 'oneOf'];

    /** Keywords with a map of subschemas applied to the same value (`dependencies` is the pre-2019 form). */
    private const array SAME_VALUE_MAP = ['dependentSchemas', 'dependencies'];

    /** Keywords with one subschema applied to a part of the value. */
    private const array CHILD_SCHEMA = [
        'items', 'additionalItems', 'additionalProperties', 'unevaluatedItems', 'unevaluatedProperties',
        'contains', 'propertyNames', 'contentSchema',
    ];

    /** Keywords with a list of subschemas applied to parts of the value (`items` as a list before 2020-12). */
    private const array CHILD_LIST = ['prefixItems', 'items'];

    /** Keywords with a map of subschemas applied to parts of the value, or only reachable through `$ref`. */
    private const array CHILD_MAP = ['properties', 'patternProperties', '$defs', 'definitions'];

    private const array UNSUPPORTED_KEYWORDS = ['$dynamicRef', '$recursiveRef'];

    /**
     * Subschemas a template may have. Real templates have dozens; a very long `$ref` chain (tens of thousands)
     * also exhausts Opis' memory without any cycle.
     */
    private const int MAX_SUBSCHEMAS = 2000;

    /**
     * Schemas applied to one value, counting repetitions. `{"allOf": [{"$ref": "#/$defs/b"}, {"$ref": "#/$defs/b"}]}`
     * repeated over a few levels has no cycle, but doubles the work at each level.
     */
    private const int MAX_EXPANSION = 10000;

    /**
     * pt_BR reason why the schema cannot be used safely, or null when it is safe to validate with it.
     */
    public function problem(object|bool $schema): ?string
    {
        /** @var array<string, list<string>> $sameValueEdges pointer → pointers applied to the same value */
        $sameValueEdges = [];
        $queue = [''];

        for ($next = 0; $next < count($queue); $next++) {
            $pointer = $queue[$next];
            if (isset($sameValueEdges[$pointer])) {
                continue;
            }

            if (count($sameValueEdges) >= self::MAX_SUBSCHEMAS) {
                return sprintf('o schema é grande demais (mais de %d subschemas)', self::MAX_SUBSCHEMAS);
            }

            $node = $this->valueAt($schema, $pointer);
            if (! $node instanceof stdClass) {
                $sameValueEdges[$pointer] = [];

                continue;
            }

            foreach (self::UNSUPPORTED_KEYWORDS as $keyword) {
                if (property_exists($node, $keyword)) {
                    return sprintf('«%s» não é suportado em params_schema', $keyword);
                }
            }

            $sameValue = $this->subschemas($node, $pointer, self::SAME_VALUE_SCHEMA, self::SAME_VALUE_LIST, self::SAME_VALUE_MAP);

            if (property_exists($node, '$ref')) {
                $targets = $this->refTargets($schema, $pointer, $node->{'$ref'});
                if (is_string($targets)) {
                    return $targets;
                }
                array_push($sameValue, ...$targets);
            }

            $sameValueEdges[$pointer] = $sameValue;
            array_push($queue, ...$sameValue, ...$this->subschemas($node, $pointer, self::CHILD_SCHEMA, self::CHILD_LIST, self::CHILD_MAP));
        }

        $cycle = $this->findCycle($sameValueEdges);
        if ($cycle !== null) {
            return sprintf('referência circular: «#%s» volta a ser aplicado ao mesmo valor sem fim', $cycle);
        }

        /** @var array<string, int> $expansion */
        $expansion = [];
        foreach (array_keys($sameValueEdges) as $pointer) {
            if ($this->expansion($pointer, $sameValueEdges, $expansion) > self::MAX_EXPANSION) {
                return sprintf('as referências de «#%s» se multiplicam demais (mais de %d aplicações ao mesmo valor)', $pointer, self::MAX_EXPANSION);
            }
        }

        return null;
    }

    /**
     * Number of schemas applied to one value when `$pointer` is applied to it, capped just above the limit.
     * The graph has no cycle here, and at most {@see self::MAX_SUBSCHEMAS} nodes bound the recursion depth.
     *
     * @param  array<string, list<string>>  $edges
     * @param  array<string, int>  $memo
     */
    private function expansion(string $pointer, array $edges, array &$memo): int
    {
        if (isset($memo[$pointer])) {
            return $memo[$pointer];
        }

        $total = 1;
        foreach ($edges[$pointer] ?? [] as $target) {
            $total = min(self::MAX_EXPANSION + 1, $total + $this->expansion($target, $edges, $memo));
        }

        return $memo[$pointer] = $total;
    }

    /**
     * Pointers of the subschemas of `$node` under the given keywords.
     *
     * @param  list<string>  $single
     * @param  list<string>  $lists
     * @param  list<string>  $maps
     * @return list<string>
     */
    private function subschemas(stdClass $node, string $pointer, array $single, array $lists, array $maps): array
    {
        $pointers = [];

        foreach ($single as $keyword) {
            if (isset($node->{$keyword}) && ($node->{$keyword} instanceof stdClass || is_bool($node->{$keyword}))) {
                $pointers[] = $this->child($pointer, $keyword);
            }
        }

        foreach ($lists as $keyword) {
            if (isset($node->{$keyword}) && is_array($node->{$keyword})) {
                foreach (array_keys($node->{$keyword}) as $index) {
                    $pointers[] = $this->child($this->child($pointer, $keyword), (string) $index);
                }
            }
        }

        foreach ($maps as $keyword) {
            if (isset($node->{$keyword}) && $node->{$keyword} instanceof stdClass) {
                foreach (get_object_vars($node->{$keyword}) as $name => $value) {
                    if ($value instanceof stdClass || is_bool($value)) {
                        $pointers[] = $this->child($this->child($pointer, $keyword), (string) $name);
                    }
                }
            }
        }

        return $pointers;
    }

    /**
     * Pointers a `$ref` at `$pointer` may resolve to, or a pt_BR reason when it is not an internal reference.
     *
     * @return list<string>|string
     */
    private function refTargets(object|bool $schema, string $pointer, mixed $ref): array|string
    {
        if (! is_string($ref) || ! str_starts_with($ref, '#')) {
            return sprintf(
                'a referência %s não é suportada; use apenas referências internas (#, #/… ou #âncora)',
                is_string($ref) ? "«{$ref}»" : '$ref não textual',
            );
        }

        $fragment = rawurldecode(substr($ref, 1));

        if ($fragment === '' || str_starts_with($fragment, '/')) {
            return array_values(array_filter(
                array_map(fn (string $base): string => $base.$fragment, $this->resourceRoots($schema, $pointer)),
                fn (string $target): bool => $this->exists($schema, $target),
            ));
        }

        return $this->anchors($schema, $fragment);
    }

    /**
     * Pointers of the document root and of every ancestor of `$pointer` (itself included) that declares an `$id`:
     * the places a `#/…` reference could be relative to.
     *
     * @return list<string>
     */
    private function resourceRoots(object|bool $schema, string $pointer): array
    {
        $roots = [''];
        $current = '';

        foreach ($this->segments($pointer) as $segment) {
            $current = $this->child($current, $segment);
            $node = $this->valueAt($schema, $current);

            if ($node instanceof stdClass && isset($node->{'$id'}) && is_string($node->{'$id'}) && ! str_starts_with($node->{'$id'}, '#')) {
                $roots[] = $current;
            }
        }

        return $roots;
    }

    /**
     * Pointers of every object declaring the anchor `$name` (`$anchor`, `$dynamicAnchor`, or an `$id` ending in `#name`).
     *
     * @return list<string>
     */
    private function anchors(mixed $value, string $name, string $pointer = ''): array
    {
        $found = [];

        if ($value instanceof stdClass) {
            if (($value->{'$anchor'} ?? null) === $name
                || ($value->{'$dynamicAnchor'} ?? null) === $name
                || (is_string($value->{'$id'} ?? null) && str_ends_with($value->{'$id'}, '#'.$name))) {
                $found[] = $pointer;
            }

            foreach (get_object_vars($value) as $key => $child) {
                array_push($found, ...$this->anchors($child, $name, $this->child($pointer, (string) $key)));
            }
        } elseif (is_array($value)) {
            foreach ($value as $index => $child) {
                array_push($found, ...$this->anchors($child, $name, $this->child($pointer, (string) $index)));
            }
        }

        return $found;
    }

    /**
     * A node that closes a cycle in the graph, or null when there is none (iterative depth-first search).
     *
     * @param  array<string, list<string>>  $edges
     */
    private function findCycle(array $edges): ?string
    {
        $visiting = 1;
        $done = 2;
        /** @var array<string, int> $state */
        $state = [];

        foreach (array_keys($edges) as $start) {
            if (isset($state[$start])) {
                continue;
            }

            $state[$start] = $visiting;
            /** @var list<array{string, int}> $stack */
            $stack = [[$start, 0]];

            while ($stack !== []) {
                $top = count($stack) - 1;
                [$node, $next] = $stack[$top];
                $target = $edges[$node][$next] ?? null;

                if ($target === null) {
                    $state[$node] = $done;
                    array_pop($stack);

                    continue;
                }

                $stack[$top][1]++;

                if (($state[$target] ?? null) === $visiting) {
                    return $target;
                }

                if (! isset($state[$target])) {
                    $state[$target] = $visiting;
                    $stack[] = [$target, 0];
                }
            }
        }

        return null;
    }

    private function exists(object|bool $schema, string $pointer): bool
    {
        return $this->lookup($schema, $pointer)[0];
    }

    /**
     * Value at a JSON Pointer (RFC 6901); null when it does not exist.
     */
    private function valueAt(object|bool $schema, string $pointer): mixed
    {
        return $this->lookup($schema, $pointer)[1];
    }

    /**
     * @return array{bool, mixed} whether the pointer exists, and its value
     */
    private function lookup(object|bool $schema, string $pointer): array
    {
        $value = $schema;

        foreach ($this->segments($pointer) as $segment) {
            if ($value instanceof stdClass && property_exists($value, $segment)) {
                $value = $value->{$segment};
            } elseif (is_array($value) && preg_match('/^(0|[1-9][0-9]*)$/', $segment) === 1 && array_key_exists((int) $segment, $value)) {
                $value = $value[(int) $segment];
            } else {
                return [false, null];
            }
        }

        return [true, $value];
    }

    /**
     * @return list<string>
     */
    private function segments(string $pointer): array
    {
        if ($pointer === '') {
            return [];
        }

        return array_map(
            static fn (string $segment): string => str_replace(['~1', '~0'], ['/', '~'], $segment),
            explode('/', substr($pointer, 1)),
        );
    }

    private function child(string $pointer, string $segment): string
    {
        return $pointer.'/'.str_replace(['~', '/'], ['~0', '~1'], $segment);
    }
}
