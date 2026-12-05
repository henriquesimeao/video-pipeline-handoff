<?php

declare(strict_types=1);

namespace App\Domain\Scripts;

use stdClass;

/**
 * Finds what would make Opis recurse forever, or explode, before a template `params_schema` is used.
 *
 * Opis 2 follows `{"$ref": "#"}` without limit and exhausts memory, a fatal error that cannot be caught, so
 * nothing may reach Opis unless this guard accepts it. A cycle is only dangerous when it applies a schema to
 * the **same** value again (through `$ref`, `allOf`, `anyOf`, `oneOf`, `not`, `if`/`then`/`else`,
 * `dependentSchemas`). Cycles that descend into the data first (`properties`, `items`…) end with the data and
 * stay allowed, e.g. a tree `{"properties": {"children": {"items": {"$ref": "#"}}}}`; the work they cause on
 * the actual data is bounded separately by {@see SchemaWorkBudget}.
 *
 * Keywords and references are read like Opis reads them (see {@see SchemaDocument}): draft-06/07 objects with
 * `$ref` apply only `$ref`, `dependencies` is ignored from 2019-09 on, and `#/…` pointers are decoded exactly
 * like `JsonPointer::parse()`.
 *
 * Only internal references can be checked, so they are the only ones accepted: `#`, `#/json/pointer` and
 * `#anchor`. Other URIs, `$dynamicRef` and `$recursiveRef` are reported as unsupported (decision 43 already
 * forbids external references), and so is an `$id` with a fragment. The analysis over-approximates: when a
 * reference could resolve to more than one place (nested `$id`), every candidate is followed.
 *
 * Subschemas under `$defs`/`definitions` are checked even when no `$ref` uses them: a cycle in an unused
 * definition is rejected on purpose, since the next edit of the template could start using it.
 */
final class SchemaReferenceGuard
{
    /**
     * Subschemas a template may have. Real templates have dozens; a very long `$ref` chain (tens of thousands)
     * also exhausts Opis' memory without any cycle.
     */
    public const int MAX_SUBSCHEMAS = 2000;

    /**
     * Schemas applied to one value, counting repetitions. `{"allOf": [{"$ref": "#/$defs/b"}, {"$ref": "#/$defs/b"}]}`
     * repeated over a few levels has no cycle, but doubles the work at each level.
     */
    public const int MAX_EXPANSION = 10000;

    /**
     * pt_BR reason why the schema cannot be used safely, or null when it is safe to validate with it.
     */
    public function problem(object|bool $schema): ?string
    {
        return $this->analyse(new SchemaDocument($schema))['problem'];
    }

    /**
     * Same as {@see self::problem()}, reading the schema through a document the caller reuses afterwards (the
     * importer shares it with {@see SchemaWorkBudget::workUsedIn()}).
     */
    public function problemIn(SchemaDocument $document): ?string
    {
        return $this->analyse($document)['problem'];
    }

    /**
     * Every subschema of a schema the guard accepts (pointer → subschema), root included, in discovery order.
     * Empty when {@see self::problem()} is not null.
     *
     * @return array<string, stdClass|bool>
     */
    public function subschemas(object|bool $schema): array
    {
        $document = new SchemaDocument($schema);
        $analysis = $this->analyse($document);
        if ($analysis['problem'] !== null) {
            return [];
        }

        $subschemas = [];

        foreach (array_keys($analysis['edges']) as $pointer) {
            $value = $document->valueAt($pointer);
            if ($value instanceof stdClass || is_bool($value)) {
                $subschemas[$pointer] = $value;
            }
        }

        return $subschemas;
    }

    /**
     * pt_BR reason when a `$ref` of a schema the guard accepts points to nothing (Opis would fail when it
     * reaches it), or null. Not used by the importer, which reports that only when the reference is evaluated.
     */
    public function unresolvedReference(object|bool $schema): ?string
    {
        $analysis = $this->analyse(new SchemaDocument($schema));

        return $analysis['problem'] === null ? $analysis['unresolved'] : null;
    }

    /**
     * @return array{problem: ?string, unresolved: ?string, edges: array<string, list<string>>}
     */
    private function analyse(SchemaDocument $document): array
    {
        $failed = static fn (string $problem): array => ['problem' => $problem, 'unresolved' => null, 'edges' => []];

        $treeProblem = $document->treeProblem();
        if ($treeProblem !== null) {
            return $failed($treeProblem);
        }

        /** @var array<string, list<string>> $sameValueEdges pointer → pointers applied to the same value */
        $sameValueEdges = [];
        $unresolved = null;
        $queue = [''];

        for ($next = 0; $next < count($queue); $next++) {
            $pointer = $queue[$next];
            if (isset($sameValueEdges[$pointer])) {
                continue;
            }

            if (count($sameValueEdges) >= self::MAX_SUBSCHEMAS) {
                return $failed(sprintf('o schema é grande demais (mais de %d subschemas)', self::MAX_SUBSCHEMAS));
            }

            $node = $document->node($pointer);
            if ($node === null) {
                $sameValueEdges[$pointer] = [];

                continue;
            }

            if ($node->unsupportedKeyword !== null) {
                return $failed(sprintf('«%s» não é suportado em params_schema', $node->unsupportedKeyword));
            }

            $sameValue = $node->sameValueSubschemas();

            if ($node->hasRef) {
                $targets = $document->refTargets($pointer, $node->ref);
                if (is_string($targets)) {
                    return $failed($targets);
                }

                if ($targets === [] && $unresolved === null) {
                    $unresolved = sprintf('a referência «%s» em «#%s» não aponta para nenhum subschema', (string) $node->ref, $pointer);
                }

                array_push($sameValue, ...$targets);
            }

            $sameValueEdges[$pointer] = $sameValue;
            array_push($queue, ...$sameValue, ...$node->otherSubschemas());
        }

        $cycle = $this->findCycle($sameValueEdges);
        if ($cycle !== null) {
            return $failed(sprintf('referência circular: «#%s» volta a ser aplicado ao mesmo valor sem fim', $cycle));
        }

        /** @var array<string, int> $expansion */
        $expansion = [];
        foreach (array_keys($sameValueEdges) as $pointer) {
            if ($this->expansion($pointer, $sameValueEdges, $expansion) > self::MAX_EXPANSION) {
                return $failed(sprintf('as referências de «#%s» se multiplicam demais (mais de %d aplicações ao mesmo valor)', $pointer, self::MAX_EXPANSION));
            }
        }

        return ['problem' => null, 'unresolved' => $unresolved, 'edges' => $sameValueEdges];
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
}
