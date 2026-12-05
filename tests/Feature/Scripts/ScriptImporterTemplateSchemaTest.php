<?php

declare(strict_types=1);

use App\Domain\Scripts\ImportIssue;
use App\Domain\Scripts\ImportResult;
use App\Models\Channel;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Template;
use Tests\Support\ScriptFixtures;

/*
 * Template schemas and numbers that must never reach Opis or the checksum unchecked (T04c). Scene s002
 * (index 1) of the example uses the `timeline` template; the channel's own `timeline` overrides the global one.
 */

beforeEach(function (): void {
    ScriptFixtures::exampleChannel();
});

/**
 * The example with the channel's `timeline` template set to `$schema` and scene s002's params set to `$params`.
 */
function importWithTimeline(string $schema, mixed $params = null): ImportResult
{
    Template::factory()->for(Channel::query()->findOrFail(ScriptFixtures::EXAMPLE_CHANNEL_ID))->create([
        'key' => 'timeline',
        'params_schema' => json_decode($schema, false, 512, JSON_THROW_ON_ERROR),
    ]);

    return importScript(ScriptFixtures::mutated(function (array $s) use ($params): array {
        if ($params !== null) {
            $s['scenes'][1]['visual']['params'] = $params;
        }

        return $s;
    }));
}

/**
 * `$depth` nested lists (`$key` null) or objects `{"c": {"c": …}}`, as decoded params.
 */
function nestedValue(int $depth, ?string $key = null): mixed
{
    $value = $key === null ? [] : new stdClass;
    for ($level = 1; $level < $depth; $level++) {
        $value = $key === null ? [$value] : (object) [$key => $value];
    }

    return $value;
}

function assertNothingImported(): void
{
    expect(Script::query()->count())->toBe(0)
        ->and(ScriptRevision::query()->count())->toBe(0);
}

describe('template schema guard (review H1)', function (): void {
    it('rejects a cycle written with %2F before Opis sees it', function (): void {
        $result = importWithTimeline('{"$defs": {"a/b": {"$ref": "#/$defs/a%2Fb"}}, "$ref": "#/$defs/a%2Fb"}');

        expect(issueCodes($result))->toBe(['invalid_template_schema'])
            ->and($result->errors[0]->message)->toBe(
                'O params_schema do template «timeline» é inválido (referência circular: «#/$defs/a~1b» volta a ser aplicado ao mesmo valor sem fim). Corrija o template no painel.',
            );
        assertNothingImported();
    });
});

describe('work budget on the actual params (review H2, decision 47)', function (): void {
    it('rejects params that make the schema apply itself exponentially, fast', function (string $schema, mixed $params): void {
        $started = hrtime(true);

        $result = importWithTimeline($schema, (object) ['t' => $params]);

        expect((hrtime(true) - $started) / 1e9)->toBeLessThan(2.0)
            ->and(issueCodes($result))->toBe(['invalid_template_params'])
            ->and($result->errors[0]->path)->toBe('/scenes/1/visual/params')
            ->and($result->errors[0]->sceneId)->toBe('s002')
            ->and($result->errors[0]->message)->toBe(
                'Os parâmetros do template «timeline» exigem validação cara demais para este schema (limite de 100.000 aplicações); simplifique o template ou os parâmetros.',
            );
        assertNothingImported();
    })->with([
        'two items references in allOf, 30 nested lists' => [
            '{"$defs": {"n": {"allOf": [{"items": {"$ref": "#/$defs/n"}}, {"items": {"$ref": "#/$defs/n"}}]}}, "properties": {"t": {"$ref": "#/$defs/n"}}}',
            nestedValue(30),
        ],
        'properties and a matching patternProperties, 30 nested objects' => [
            '{"$defs": {"n": {"type": "object", "properties": {"c": {"$ref": "#/$defs/n"}}, "patternProperties": {"^c$": {"$ref": "#/$defs/n"}}}}, "properties": {"t": {"$ref": "#/$defs/n"}}}',
            nestedValue(30, 'c'),
        ],
    ]);

    it('imports a realistic binary tree', function (): void {
        $tree = static function (int $depth) use (&$tree): array {
            $node = ['label' => "n{$depth}"];
            if ($depth > 1) {
                $node['left'] = $tree($depth - 1);
                $node['right'] = $tree($depth - 1);
            }

            return $node;
        };

        $result = importWithTimeline(
            '{"$defs": {"node": {"type": "object", "additionalProperties": false, "required": ["label"], "properties": {
                "label": {"type": "string"}, "left": {"$ref": "#/$defs/node"}, "right": {"$ref": "#/$defs/node"}}}},
              "$ref": "#/$defs/node"}',
            $tree(8),
        );

        expect($result->ok)->toBeTrue()
            ->and($result->errors)->toBe([]);
    });

    it('reads the limit from config', function (): void {
        // Each template scene of the example applies the root schema plus one per param (at most 3).
        config(['pipeline.template_schema.max_applications' => 2]);

        $result = importScript(ScriptFixtures::exampleJson());

        expect(array_unique(issueCodes($result)))->toBe(['invalid_template_params'])
            ->and($result->errors[0]->sceneId)->toBe('s002')
            ->and($result->errors[0]->message)->toContain('limite de 2 aplicações');

        config(['pipeline.template_schema.max_applications' => 3]);

        expect(importScript(ScriptFixtures::exampleJson())->ok)->toBeTrue();
    });
});

describe('schemas Opis must accept', function (): void {
    it('resolves an internal $ref inside a nested $id resource', function (): void {
        $schema = '{"type": "object", "properties": {"label": {"type": "string"},
            "year": {"$id": "https://example.com/year", "$defs": {"s": {"type": "string"}}, "$ref": "#/$defs/s"}}}';

        $result = importWithTimeline($schema, ['year' => 1853, 'label' => 'Otis']);

        expect(issueCodes($result))->toBe(['invalid_template_params'])
            ->and($result->errors[0]->path)->toBe('/scenes/1/visual/params/year');
    });

    it('follows a non-cyclic $anchor', function (): void {
        $schema = '{"$defs": {"text": {"$anchor": "text", "type": "string", "minLength": 1}},
            "properties": {"year": {"$ref": "#text"}, "label": {"$ref": "#text"}}}';

        expect(importWithTimeline($schema)->ok)->toBeTrue();
    });

    it('accepts boolean schemas at the root and in subschemas', function (string $schema, bool $ok): void {
        $result = importWithTimeline($schema);

        expect($result->ok)->toBe($ok)
            ->and(array_unique(issueCodes($result)))->toBe($ok ? [] : ['invalid_template_params']);
    })->with([
        'true at the root' => ['true', true],
        'false at the root' => ['false', false],
        'true and false in subschemas' => ['{"properties": {"year": true, "label": true, "extra": false}, "not": false}', true],
        'false subschema rejecting a property' => ['{"properties": {"year": false}}', false],
    ]);
});

describe('numbers outside the float range (review L1)', function (): void {
    it('rejects them with their path before the checksum and the schema', function (): void {
        $json = ScriptFixtures::mutated(function (array $s): array {
            $s['target_duration_sec'] = 987654321;
            $s['scenes'][1]['visual']['params']['zoom'] = 123456789;

            return $s;
        });
        $json = str_replace(['987654321', '123456789'], ['1e400', '-1e400'], $json);

        $result = importScript($json);

        expect(array_map(fn (ImportIssue $issue): array => [$issue->code, $issue->path, $issue->sceneId, $issue->message], $result->errors))->toBe([
            ['invalid_number', '/target_duration_sec', null, 'Número fora do intervalo suportado em /target_duration_sec.'],
            ['invalid_number', '/scenes/1/visual/params/zoom', 's002', 'Número fora do intervalo suportado em /scenes/1/visual/params/zoom.'],
        ]);
        assertNothingImported();
    });
});
