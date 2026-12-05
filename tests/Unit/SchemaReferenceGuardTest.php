<?php

declare(strict_types=1);

use App\Domain\Scripts\SchemaReferenceGuard;

/*
 * The guard decides what may reach Opis, so these tests only call the guard: a schema the guard wrongly accepted
 * would kill the test process inside Opis.
 */

/**
 * The guard's problem for a schema given as JSON text (decoded with objects, as the importer does).
 */
function schemaProblem(string $schema): ?string
{
    return (new SchemaReferenceGuard)->problem(json_decode($schema, false, 512, JSON_THROW_ON_ERROR));
}

function cycleAt(string $pointer): string
{
    return "referência circular: «#{$pointer}» volta a ser aplicado ao mesmo valor sem fim";
}

const DRAFT_07 = 'http://json-schema.org/draft-07/schema#';

describe('JSON Pointer decoding matches Opis (review H1)', function (): void {
    it('rejects a cycle whatever the escaping of the pointer', function (string $schema, string $cycle): void {
        expect(schemaProblem($schema))->toBe(cycleAt($cycle));
    })->with([
        '%2F inside a segment' => ['{"$defs": {"a/b": {"$ref": "#/$defs/a%2Fb"}}, "$ref": "#/$defs/a%2Fb"}', '/$defs/a~1b'],
        '~1' => ['{"$defs": {"a/b": {"$ref": "#/$defs/a~1b"}}, "$ref": "#/$defs/a~1b"}', '/$defs/a~1b'],
        '~0' => ['{"$defs": {"a~b": {"$ref": "#/$defs/a~0b"}}, "$ref": "#/$defs/a~0b"}', '/$defs/a~0b'],
        '%7E1 (decoded, then unescaped)' => ['{"$defs": {"a/b": {"$ref": "#/$defs/a%7E1b"}}, "$ref": "#/$defs/a%7E1b"}', '/$defs/a~1b'],
        '%7E0' => ['{"$defs": {"a~b": {"$ref": "#/$defs/a%7E0b"}}, "$ref": "#/$defs/a%7E0b"}', '/$defs/a~0b'],
        '%24defs' => ['{"$defs": {"a": {"$ref": "#/%24defs/a"}}, "$ref": "#/%24defs/a"}', '/$defs/a'],
        '"#/" is the root for Opis' => ['{"allOf": [{"$ref": "#/"}]}', ''],
    ]);

    it('does not split a segment on %2F, as Opis does not', function (): void {
        $schema = '{"$defs": {"a": {"b": {"$ref": "#/$defs/a%2Fb"}}}, "$ref": "#/$defs/a%2Fb"}';

        expect(schemaProblem($schema))->toBeNull()
            ->and((new SchemaReferenceGuard)->unresolvedReference(json_decode($schema)))
            ->toBe('a referência «#/$defs/a%2Fb» em «#» não aponta para nenhum subschema');
    });
});

describe('cycles through each same-value keyword', function (): void {
    it('rejects them', function (string $schema, string $cycle): void {
        expect(schemaProblem($schema))->toBe(cycleAt($cycle));
    })->with([
        'allOf' => ['{"$defs": {"n": {"allOf": [{"type": "object"}, {"$ref": "#/$defs/n"}]}}, "$ref": "#/$defs/n"}', '/$defs/n'],
        'oneOf' => ['{"oneOf": [{"type": "string"}, {"$ref": "#"}]}', ''],
        'not' => ['{"not": {"$ref": "#"}}', ''],
        'if' => ['{"if": {"$ref": "#"}, "then": {"type": "object"}}', ''],
        'then' => ['{"if": {"type": "object"}, "then": {"$ref": "#"}}', ''],
        'else' => ['{"if": {"type": "string"}, "else": {"$ref": "#"}}', ''],
        'dependentSchemas' => ['{"dependentSchemas": {"year": {"$ref": "#"}}}', ''],
        '$ref: "#" inside a nested $id resource' => [
            '{"$defs": {"n": {"$id": "https://example.com/n", "anyOf": [{"type": "string"}, {"$ref": "#"}]}}, "$ref": "#/$defs/n"}',
            '/$defs/n',
        ],
        'anyOf at the document root' => ['{"anyOf": [{"type": "string"}, {"$ref": "#"}]}', ''],
        'anchor whose name has percent signs, referenced raw' => [
            '{"$defs": {"x": {"$anchor": "a%62", "allOf": [{"$ref": "#a%62"}]}}, "$ref": "#a%62"}',
            '/$defs/x',
        ],
        'anchor reached through the URL-decoded reference' => [
            '{"$defs": {"x": {"$anchor": "ab", "allOf": [{"$ref": "#a%62"}]}}, "$ref": "#a%62"}',
            '/$defs/x',
        ],
        '$anchor on the $defs map itself, whose "allOf" entry closes the cycle' => [
            '{"$defs": {"$anchor": "m", "allOf": [{"$ref": "#m"}]}, "$ref": "#m"}',
            '/$defs',
        ],
    ]);

    it('rejects a cycle in a definition nothing uses, on purpose', function (): void {
        expect(schemaProblem('{"type": "object", "$defs": {"unused": {"$ref": "#/$defs/unused"}}}'))->toBe(cycleAt('/$defs/unused'));
    });
});

describe('Opis compliant draft rules (review L2)', function (): void {
    it('ignores dependencies in draft 2020-12 and applies it in draft-07', function (): void {
        $dependencies = '"dependencies": {"year": {"$ref": "#"}}';

        expect(schemaProblem("{{$dependencies}}"))->toBeNull()
            ->and(schemaProblem('{"$schema": "'.DRAFT_07.'", '.$dependencies.'}'))->toBe(cycleAt(''));
    });

    it('ignores keywords next to $ref in draft-07 and applies them in draft 2020-12', function (): void {
        $keywords = '"definitions": {"s": {"type": "object"}}, "$ref": "#/definitions/s", "allOf": [{"$ref": "#"}]';

        expect(schemaProblem('{"$schema": "'.DRAFT_07.'", '.$keywords.'}'))->toBeNull()
            ->and(schemaProblem("{{$keywords}}"))->toBe(cycleAt(''));
    });

    it('takes the draft from the closest $schema on the path', function (): void {
        $schema = '{"$schema": "'.DRAFT_07.'", "properties": {"year": {"$schema": "https://json-schema.org/draft/2020-12/schema",
            "$ref": "#/properties/year/$defs/s", "$defs": {"s": {"type": "string"}}, "allOf": [{"$ref": "#/properties/year"}]}}}';

        expect(schemaProblem($schema))->toBe(cycleAt('/properties/year'));
    });
});

describe('unsupported constructs', function (): void {
    it('rejects them', function (string $schema, string $reason): void {
        expect(schemaProblem($schema))->toBe($reason);
    })->with([
        '$id with a pointer fragment' => [
            '{"properties": {"year": {"$id": "#/%24defs/x", "allOf": [{"$ref": "#/$defs/x"}]}}}',
            '«$id» com fragmento («#/%24defs/x») não é suportado em params_schema; use «$anchor» para nomear um subschema',
        ],
        '$id with a fragment outside any subschema' => [
            '{"const": {"$id": "https://example.com/c#x"}}',
            '«$id» com fragmento («https://example.com/c#x») não é suportado em params_schema; use «$anchor» para nomear um subschema',
        ],
        '$recursiveRef' => ['{"$recursiveAnchor": true, "items": {"$recursiveRef": "#"}}', '«$recursiveRef» não é suportado em params_schema'],
        'non-string $ref' => ['{"$ref": 5}', 'a referência $ref não textual não é suportada; use apenas referências internas (#, #/… ou #âncora)'],
    ]);
});

describe('schemas the guard accepts', function (): void {
    it('accepts them', function (bool|string $schema): void {
        $decoded = is_bool($schema) ? $schema : json_decode($schema, false, 512, JSON_THROW_ON_ERROR);
        $guard = new SchemaReferenceGuard;

        expect($guard->problem($decoded))->toBeNull()
            ->and($guard->unresolvedReference($decoded))->toBeNull();
    })->with([
        'boolean true at the root' => [true],
        'boolean false at the root' => [false],
        'boolean subschemas' => ['{"properties": {"year": true, "label": false}, "items": false, "allOf": [true], "not": false}'],
        'non-cyclic $anchor' => ['{"$defs": {"s": {"$anchor": "text", "type": "string"}}, "properties": {"year": {"$ref": "#text"}, "label": {"$ref": "#text"}}}'],
        'internal $ref inside a nested $id resource' => [
            '{"properties": {"year": {"$id": "https://example.com/year", "$defs": {"s": {"type": "string"}}, "$ref": "#/$defs/s"}}}',
        ],
        'recursive tree descending into the data' => [
            '{"$defs": {"node": {"type": "object", "properties": {"left": {"$ref": "#/$defs/node"}, "right": {"$ref": "#/$defs/node"}}}}, "$ref": "#/$defs/node"}',
        ],
        '$id with an empty fragment' => ['{"$id": "https://example.com/t#", "type": "object"}'],
    ]);

    it('lists every subschema it checked', function (): void {
        $schema = json_decode('{"properties": {"year": {"$ref": "#/$defs/s"}}, "$defs": {"s": {"type": "string"}}, "not": false}');

        expect(array_keys((new SchemaReferenceGuard)->subschemas($schema)))
            ->toEqualCanonicalizing(['', '/not', '/properties/year', '/$defs/s']);
    });

    it('lists nothing for a schema it rejects', function (): void {
        expect((new SchemaReferenceGuard)->subschemas(json_decode('{"$ref": "#"}')))->toBe([]);
    });
});
