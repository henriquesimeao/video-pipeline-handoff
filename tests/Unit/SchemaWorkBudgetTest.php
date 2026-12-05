<?php

declare(strict_types=1);

use App\Domain\Scripts\SchemaWorkBudget;

/**
 * Applications counted for a schema and data given as JSON text (decoded with objects, as the importer does).
 */
function schemaApplications(string $schema, string $data, int $limit = 100_000): int
{
    return (new SchemaWorkBudget)->applications(
        json_decode($schema, false, 512, JSON_THROW_ON_ERROR),
        json_decode($data, false, 512, JSON_THROW_ON_ERROR),
        $limit,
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
    expect(schemaApplications($schema, $data))->toBe($expected);
})->with([
    'root only' => ['{"type": "object"}', '{"a": 1}', 1],
    'properties present in the data' => ['{"properties": {"a": {"type": "string"}, "b": {"type": "string"}}}', '{"a": "x"}', 2],
    'additionalProperties only for unchecked properties' => [
        '{"properties": {"a": true}, "patternProperties": {"^x": true}, "additionalProperties": {"type": "string"}}',
        '{"a": 1, "x1": 2, "b": 3, "c": 4}',
        5,
    ],
    'propertyNames for every name' => ['{"propertyNames": {"maxLength": 3}}', '{"a": 1, "b": 2}', 3],
    'dependentSchemas only when the property is present' => ['{"dependentSchemas": {"a": {"required": ["b"]}, "z": {"required": ["b"]}}}', '{"a": 1}', 2],
    'prefixItems, then items for the rest' => ['{"prefixItems": [true, true], "items": {"type": "string"}}', '[1, 2, 3, 4]', 5],
    'contains for every item' => ['{"contains": {"type": "string"}}', '[1, 2, 3]', 4],
    'all branches of anyOf and if/then/else' => ['{"anyOf": [true, true], "if": true, "then": true, "else": true}', '1', 6],
    '$ref and its target' => ['{"$defs": {"s": {"type": "string"}}, "properties": {"a": {"$ref": "#/$defs/s"}}}', '{"a": "x"}', 3],
    'draft-07 ignores keywords next to $ref' => [
        '{"$schema": "http://json-schema.org/draft-07/schema#", "definitions": {"s": true}, "properties": {"a": {"$ref": "#/definitions/s", "allOf": [true, true]}}}',
        '{"a": 1}',
        3,
    ],
    'draft 2020-12 applies keywords next to $ref' => [
        '{"$defs": {"s": true}, "properties": {"a": {"$ref": "#/$defs/s", "allOf": [true, true]}}}',
        '{"a": 1}',
        5,
    ],
]);

it('stops as soon as a schema applies itself twice per data level (review H2)', function (string $schema, string $data): void {
    $started = hrtime(true);

    $count = schemaApplications($schema, $data);

    expect($count)->toBe(100_001)
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(2.0);
})->with([
    'two items references in allOf, 30 nested lists' => [DOUBLING_ITEMS_SCHEMA, nestedParams(30)],
    'properties and a matching patternProperties, 30 nested objects' => [DOUBLING_PROPERTIES_SCHEMA, nestedParams(30, 'c')],
]);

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

    // 6 levels = 63 nodes: each node is reached through a `$ref`, plus its `value`.
    expect(schemaApplications($schema, (string) json_encode($tree(6))))->toBe(1 + 63 + 62 + 63);
});

it('honours the given limit', function (): void {
    $schema = '{"properties": {"a": true, "b": true}}';

    expect(schemaApplications($schema, '{"a": 1, "b": 2}', 1))->toBe(2)
        ->and(schemaApplications($schema, '{"a": 1, "b": 2}', 5))->toBe(3);
});
