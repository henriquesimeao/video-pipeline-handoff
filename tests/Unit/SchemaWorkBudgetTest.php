<?php

declare(strict_types=1);

use App\Domain\Scripts\SchemaDocument;
use App\Domain\Scripts\SchemaReferenceGuard;
use App\Domain\Scripts\SchemaWorkBudget;

/**
 * Work units counted for a schema and data given as JSON text (decoded with objects, as the importer does);
 * null when they pass `$remaining`.
 */
function schemaWork(string $schema, string $data, int $remaining = 100_000): ?int
{
    return (new SchemaWorkBudget)->workUsed(
        json_decode($schema, false, 512, JSON_THROW_ON_ERROR),
        json_decode($data, false, 512, JSON_THROW_ON_ERROR),
        $remaining,
    );
}

/**
 * `{"t": [[[…]]]}` with `$depth` nested lists, or `{"t": {"c": {"c": …}}}` with `$key`.
 */
function nestedParams(int $depth, ?string $key = null): string
{
    $value = $key === null ? '[]' : '{}';
    for ($level = 1; $level < $depth; $level++) {
        $value = $key === null ? "[{$value}]" : "{\"{$key}\": {$value}}";
    }

    return "{\"t\": {$value}}";
}

const DOUBLING_ITEMS_SCHEMA = '{"$defs": {"n": {"allOf": [{"items": {"$ref": "#/$defs/n"}}, {"items": {"$ref": "#/$defs/n"}}]}}, "properties": {"t": {"$ref": "#/$defs/n"}}}';

const DOUBLING_PROPERTIES_SCHEMA = '{"$defs": {"n": {"type": "object", "properties": {"c": {"$ref": "#/$defs/n"}}, "patternProperties": {"^c$": {"$ref": "#/$defs/n"}}}}, "properties": {"t": {"$ref": "#/$defs/n"}}}';

it('counts the root and each subschema applied to the data', function (string $schema, string $data, int $expected): void {
    expect(schemaWork($schema, $data))->toBe($expected);
})->with([
    'root only' => ['{"type": "object"}', '{"a": 1}', 1],
    'properties: its keys, then the ones present in the data' => ['{"properties": {"a": {"type": "string"}, "b": {"type": "string"}}}', '{"a": "x"}', 1 + 2 + 1],
    'additionalProperties only for unchecked properties, plus 4 properties × 1 pattern and the loop' => [
        '{"properties": {"a": true}, "patternProperties": {"^x": true}, "additionalProperties": {"type": "string"}}',
        '{"a": 1, "x1": 2, "b": 3, "c": 4}',
        1 + 1 + 4 + 4 + 4,
    ],
    'propertyNames for every name' => ['{"propertyNames": {"maxLength": 3}}', '{"a": 1, "b": 2}', 1 + 2 + 2],
    'dependentSchemas: its keys, then the present ones with their required name' => [
        '{"dependentSchemas": {"a": {"required": ["b"]}, "z": {"required": ["b"]}}}',
        '{"a": 1}',
        1 + 2 + 1 + 1,
    ],
    'prefixItems, then items for the rest' => ['{"prefixItems": [true, true], "items": {"type": "string"}}', '[1, 2, 3, 4]', 1 + 4 + 4],
    'contains for every item' => ['{"contains": {"type": "string"}}', '[1, 2, 3]', 1 + 3 + 3],
    'all branches of anyOf and if/then/else' => ['{"anyOf": [true, true], "if": true, "then": true, "else": true}', '1', 6],
    '$ref and its target' => ['{"$defs": {"s": {"type": "string"}}, "properties": {"a": {"$ref": "#/$defs/s"}}}', '{"a": "x"}', 1 + 1 + 2],
    'draft-07 ignores keywords next to $ref' => [
        '{"$schema": "http://json-schema.org/draft-07/schema#", "definitions": {"s": true}, "properties": {"a": {"$ref": "#/definitions/s", "allOf": [true, true], "enum": [1, 2, 3]}}}',
        '{"a": 1}',
        1 + 1 + 2,
    ],
    'draft 2020-12 applies keywords next to $ref' => [
        '{"$defs": {"s": true}, "properties": {"a": {"$ref": "#/$defs/s", "allOf": [true, true]}}}',
        '{"a": 1}',
        1 + 1 + 4,
    ],
]);

describe('keyword costs (decision 62)', function (): void {
    it('adds the work of keywords that grow with the data or the schema', function (string $schema, string $data, int $expected): void {
        expect(schemaWork($schema, $data))->toBe($expected);
    })->with([
        'uniqueItems: n·(n−1)/2 pairs' => ['{"uniqueItems": true}', '[1, 2, 3, 4, 5]', 1 + 10],
        'uniqueItems on an odd count' => ['{"uniqueItems": true}', '[1, 2, 3]', 1 + 3],
        'uniqueItems: false costs nothing' => ['{"uniqueItems": false}', '[1, 2, 3, 4, 5]', 1],
        'uniqueItems only on lists' => ['{"uniqueItems": true}', '{"a": 1, "b": 2}', 1],
        'patternProperties: properties × patterns, even without a match, plus the loop' => [
            '{"patternProperties": {"^x": true, "^y": true, "^z": true}}',
            '{"a": 1, "b": 2}',
            1 + 6 + 2,
        ],
        'patternProperties only on objects' => ['{"patternProperties": {"^x": true}}', '[1, 2]', 1],
        'enum: its entries, on any value' => ['{"enum": [1, 2, 3, "a"]}', '"a"', 1 + 4],
        'const: 1' => ['{"const": {"a": [1, 2, 3]}}', '{"a": [1, 2, 3]}', 1 + 1],
        'required: its names, on objects' => ['{"required": ["a", "b", "c"]}', '{"a": 1}', 1 + 3],
        'required ignored on other values' => ['{"required": ["a", "b", "c"]}', '"a"', 1],
        'dependentRequired: its keys and every name listed' => ['{"dependentRequired": {"a": ["b", "c"], "z": ["y"]}}', '{"a": 1}', 1 + 2 + 3],
        'draft-07 dependencies in list form' => [
            '{"$schema": "http://json-schema.org/draft-07/schema#", "dependencies": {"a": ["b", "c"]}}',
            '{"a": 1}',
            1 + 1 + 2,
        ],
        'every application pays its keywords' => ['{"items": {"enum": [1, 2]}}', '[1, 2, 1]', 1 + 3 + 3 * (1 + 2)],
    ]);

    it('rejects uniqueItems over 25 000 numbers fast', function (): void {
        $data = (string) json_encode(range(1, 25_000));
        $started = hrtime(true);

        expect(schemaWork('{"uniqueItems": true}', $data))->toBeNull()
            ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(2.0)
            ->and(schemaWork('{"uniqueItems": true}', (string) json_encode(range(1, 100))))->toBe(1 + 4950);
    });

    it('rejects 1 000 patterns × 5 000 properties fast', function (): void {
        $patterns = array_fill_keys(array_map(fn (int $i): string => "^p{$i}$", range(1, 1000)), true);
        $properties = array_fill_keys(array_map(fn (int $i): string => "k{$i}", range(1, 5000)), 1);
        $started = hrtime(true);

        expect(schemaWork((string) json_encode(['patternProperties' => $patterns]), (string) json_encode($properties)))->toBeNull()
            ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(2.0);
    });

    it('rejects an enum of 20 000 entries over 99 999 items fast', function (): void {
        $schema = (string) json_encode(['items' => ['enum' => range(1, 20_000)]]);
        $started = hrtime(true);

        expect(schemaWork($schema, (string) json_encode(array_fill(0, 99_999, 1))))->toBeNull()
            ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(2.0);
    });

    it('never overflows on huge products', function (): void {
        $data = (string) json_encode(range(1, 3000));

        expect(schemaWork('{"uniqueItems": true}', $data, PHP_INT_MAX))->toBe(1 + 3000 * 2999 / 2)
            ->and(schemaWork('{"uniqueItems": true}', $data, 3000 * 2999 / 2))->toBeNull();
    });
});

it('stops as soon as a schema applies itself twice per data level (review H2)', function (string $schema, string $data): void {
    $started = hrtime(true);

    $work = schemaWork($schema, $data);

    expect($work)->toBeNull()
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(2.0);
})->with([
    'two items references in allOf, 30 nested lists' => [DOUBLING_ITEMS_SCHEMA, nestedParams(30)],
    'properties and a matching patternProperties, 30 nested objects' => [DOUBLING_PROPERTIES_SCHEMA, nestedParams(30, 'c')],
]);

it('counts 5·2^d − 4 units for the doubling schema over d nested lists', function (): void {
    // Root and its one `properties` key, `properties.t`, then each level: `n`, its two `allOf` branches, and
    // through each branch the loop over the (single) item, the `items` schema and its `$ref` back to `n`.
    // The innermost list is empty, so its branches loop over nothing.
    expect(schemaWork(DOUBLING_ITEMS_SCHEMA, nestedParams(14)))->toBe(5 * 2 ** 14 - 4);
});

it('stays far below the limit for a realistic binary tree', function (): void {
    $tree = static function (int $depth) use (&$tree): array {
        $node = ['value' => "n{$depth}"];
        if ($depth > 1) {
            $node['left'] = $tree($depth - 1);
            $node['right'] = $tree($depth - 1);
        }

        return $node;
    };

    $schema = '{"$defs": {"node": {"type": "object", "required": ["value"], "properties": {"value": {"type": "string"},
        "left": {"$ref": "#/$defs/node"}, "right": {"$ref": "#/$defs/node"}}}}, "$ref": "#/$defs/node"}';

    // 6 levels = 63 nodes: each node is reached through a `$ref` (62 of them through `left`/`right`), plus its
    // `value`, its `required` name and the 3 keys of `properties`.
    expect(schemaWork($schema, (string) json_encode($tree(6))))->toBe(1 + 63 + 62 + 63 + 63 + 3 * 63);
});

it('honours the remaining budget', function (): void {
    $schema = '{"properties": {"a": true, "b": true}}';

    expect(schemaWork($schema, '{"a": 1, "b": 2}', 4))->toBeNull()
        ->and(schemaWork($schema, '{"a": 1, "b": 2}', 5))->toBe(5)
        ->and(schemaWork($schema, '{"a": 1, "b": 2}', 0))->toBeNull();
});

it('keeps no state between calls', function (): void {
    $budget = new SchemaWorkBudget;
    $schema = json_decode('{"patternProperties": {"^a": true}}');
    $data = json_decode('{"a": 1, "b": 2}');

    // Root, 2 properties × 1 pattern, the loop over 2 properties, the match of "a".
    expect($budget->workUsed($schema, $data, 100))->toBe(1 + 2 + 2 + 1)
        ->and($budget->workUsed($schema, $data, 100))->toBe(1 + 2 + 2 + 1);
});

it('gives the same count through a shared document, call after call', function (): void {
    $budget = new SchemaWorkBudget;
    $document = new SchemaDocument(json_decode(DOUBLING_ITEMS_SCHEMA));
    $data = json_decode(nestedParams(10));

    expect($budget->workUsedIn($document, $data, 1_000_000))->toBe(5 * 2 ** 10 - 4)
        ->and($budget->workUsedIn($document, $data, 1_000_000))->toBe(5 * 2 ** 10 - 4);
});

describe('loops over the data (review M1, M3)', function (): void {
    it('loops only when a keyword targets the properties or items', function (string $schema, string $data, int $expected): void {
        expect(schemaWork($schema, $data))->toBe($expected);
    })->with([
        'no keyword for the properties: no loop' => ['{"type": "object", "minProperties": 1}', '{"a": 1, "b": 2, "c": 3}', 1],
        'no keyword for the items: no loop' => ['{"type": "array", "minItems": 1}', '[1, 2, 3]', 1],
        'only prefixItems: the leading items' => ['{"prefixItems": [true, true]}', '[1, 2, 3, 4, 5]', 1 + 2 + 2],
        'only items as a list (draft-07): the leading items' => [
            '{"$schema": "http://json-schema.org/draft-07/schema#", "items": [true]}',
            '[1, 2, 3]',
            1 + 1 + 1,
        ],
        'only properties: its keys, not the data' => ['{"properties": {"a": true}}', '{"a": 1, "b": 2, "c": 3}', 1 + 1 + 1],
    ]);

    it('handles a doubling allOf (~8 000 applications) over 100 000 properties fast', function (array $leaf, ?int $expected): void {
        // 11 levels of `allOf: [{"$ref": next}, {"$ref": next}]`: 2^13 − 3 = 8 189 applications to the same
        // value, just within the guard's limit of 10 000. With a leaf that loops over the properties, each of
        // the 2 048 leaves costs 100 000; without one, nothing loops (before, every application looped).
        $defs = ['l11' => $leaf];
        for ($level = 10; $level >= 0; $level--) {
            $next = '#/$defs/l'.($level + 1);
            $defs["l{$level}"] = ['allOf' => [['$ref' => $next], ['$ref' => $next]]];
        }
        $schema = (string) json_encode(['$defs' => $defs, '$ref' => '#/$defs/l0']);
        $data = (string) json_encode(array_fill_keys(array_map(fn (int $i): string => "p{$i}", range(1, 100_000)), 1));

        expect((new SchemaReferenceGuard)->problem(json_decode($schema)))->toBeNull();

        $started = hrtime(true);

        expect(schemaWork($schema, $data, 1_000_000))->toBe($expected)
            ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(2.0);
    })->with([
        'leaf looping over the properties: rejected' => [['additionalProperties' => ['type' => 'integer']], null],
        'leaf without property keywords: root + 8 189 applications' => [['minProperties' => 1], 1 + 8189],
    ]);

    it('rejects items with 1 999 properties over 99 000 empty objects fast', function (): void {
        $properties = array_fill_keys(array_map(fn (int $i): string => "p{$i}", range(1, 1999)), ['type' => 'string']);
        $schema = (string) json_encode(['items' => ['properties' => $properties]]);
        $data = '['.implode(',', array_fill(0, 99_000, '{}')).']';
        $started = hrtime(true);

        expect(schemaWork($schema, $data, 1_000_000))->toBeNull()
            ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(2.0);
    });
});
