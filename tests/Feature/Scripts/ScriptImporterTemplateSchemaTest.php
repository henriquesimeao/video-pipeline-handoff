<?php

declare(strict_types=1);

use App\Domain\Scripts\ImportIssue;
use App\Domain\Scripts\ImportResult;
use App\Domain\Scripts\JsonSchemaValidator;
use App\Domain\Scripts\SchemaDocument;
use App\Models\Channel;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Template;
use Opis\JsonSchema\Parsers\SchemaParser;
use Tests\Support\CountingSchemaParser;
use Tests\Support\ParseCounter;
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
            ->and($result->errors[0]->message)->toBe(BUDGET_EXHAUSTED_MESSAGE);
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

    it('costs the example 25 work units and reads the limit from config', function (): void {
        // s002 (timeline): root + 2 keys of properties + 2 required names + loop over 2 params (because of
        // additionalProperties) + 2 params = 9; s003 and s004 (labeled_diagram): root + 2 keys + 1 required
        // name + loop over 2 params + 2 params = 8 each.
        config(['pipeline.template_schema.max_applications' => 24]);

        $result = importScript(ScriptFixtures::exampleJson());

        expect(issueCodes($result))->toBe(['invalid_template_params'])
            ->and($result->errors[0]->sceneId)->toBe('s004')
            ->and($result->errors[0]->message)->toContain('limite de 24 unidades de trabalho por import');

        config(['pipeline.template_schema.max_applications' => 25]);

        expect(importScript(ScriptFixtures::exampleJson())->ok)->toBeTrue();
    });

    it('shares the counter between two template keys', function (): void {
        // s002 (timeline) uses 9 units; s003 (labeled_diagram) needs 8 more.
        config(['pipeline.template_schema.max_applications' => 16]);

        $result = importScript(ScriptFixtures::exampleJson());

        expect(issueCodes($result))->toBe(['invalid_template_params'])
            ->and($result->errors[0]->sceneId)->toBe('s003');

        // With 17 units, s002 and s003 fit and s004 (labeled_diagram again) runs out.
        config(['pipeline.template_schema.max_applications' => 17]);

        expect(importScript(ScriptFixtures::exampleJson())->errors[0]->sceneId)->toBe('s004');
    });
});

const BUDGET_EXHAUSTED_MESSAGE = 'Os parâmetros de template deste roteiro exigem validação cara demais no total (limite de 1.000.000 unidades de trabalho por import); simplifique os templates ou os parâmetros.';

const DOUBLING_TEMPLATE_SCHEMA = '{"$defs": {"n": {"allOf": [{"items": {"$ref": "#/$defs/n"}}, {"items": {"$ref": "#/$defs/n"}}]}}, "properties": {"t": {"$ref": "#/$defs/n"}}}';

/** Work units of {@see DOUBLING_TEMPLATE_SCHEMA} over 14 nested lists: 5·2^14 − 4 (see the unit test). */
const DOUBLING_14_LEVELS_UNITS = 81_916;

/**
 * The example with its scenes replaced by `$count` copies of scene s002 (timeline template), each with `$params`,
 * with ids from s000; the shorts use only s000.
 */
function scenesWithParams(int $count, mixed $params): string
{
    return ScriptFixtures::mutated(function (array $s) use ($count, $params): array {
        $template = $s['scenes'][1];
        $s['scenes'] = array_map(
            fn (int $i): array => [...$template, 'scene_id' => sprintf('s%03d', $i), 'visual' => [...$template['visual'], 'params' => $params]],
            range(0, $count - 1),
        );
        $s['shorts'] = array_map(fn (array $short): array => [...$short, 'scene_ids' => ['s000']], $s['shorts']);

        return $s;
    });
}

function channelTimeline(string $schema): void
{
    Template::factory()->for(Channel::query()->findOrFail(ScriptFixtures::EXAMPLE_CHANNEL_ID))->create([
        'key' => 'timeline',
        'params_schema' => json_decode($schema, false, 512, JSON_THROW_ON_ERROR),
    ]);
}

describe('one work budget for the whole import (decision 62)', function (): void {
    it('rejects 1 000 scenes that each fit the budget alone, with one issue, fast', function (): void {
        channelTimeline(DOUBLING_TEMPLATE_SCHEMA);
        $json = scenesWithParams(1000, (object) ['t' => nestedValue(14)]);
        $started = hrtime(true);

        $result = importScript($json);

        // Each scene uses 81 916 units: s000…s011 use 982 992 of the 1 000 000; s012 needs another 81 916.
        expect((hrtime(true) - $started) / 1e9)->toBeLessThan(5.0)
            ->and(array_map(fn (ImportIssue $issue): array => [$issue->code, $issue->path, $issue->sceneId, $issue->message], $result->errors))
            ->toBe([['invalid_template_params', '/scenes/12/visual/params', 's012', BUDGET_EXHAUSTED_MESSAGE]]);
        assertNothingImported();
    });

    it('shares the counter among the scenes', function (): void {
        channelTimeline(DOUBLING_TEMPLATE_SCHEMA);
        $json = scenesWithParams(3, (object) ['t' => nestedValue(14)]);

        config(['pipeline.template_schema.max_applications' => 3 * DOUBLING_14_LEVELS_UNITS - 1]);
        $result = importScript($json);

        expect(issueCodes($result))->toBe(['invalid_template_params'])
            ->and($result->errors[0]->sceneId)->toBe('s002');

        config(['pipeline.template_schema.max_applications' => 3 * DOUBLING_14_LEVELS_UNITS]);
        expect(importScript($json)->ok)->toBeTrue();
    });

    it('passes the same template with 3 scenes of shallower params under the default limit', function (): void {
        channelTimeline(DOUBLING_TEMPLATE_SCHEMA);

        expect(importScript(scenesWithParams(3, (object) ['t' => nestedValue(13)]))->ok)->toBeTrue();
    });

    it('stops validating the params of the scenes after the one where the budget ran out', function (): void {
        channelTimeline('{"type": "object", "required": ["year"], "properties": {"year": {"type": "string"}}}');
        config(['pipeline.template_schema.max_applications' => 11]);

        // Each scene costs 4 (root, one key of properties, year, one required name); its params are invalid
        // (year is a number). s000 and s001 use 8 units; s002 needs 4 more.
        $result = importScript(scenesWithParams(5, ['year' => 1853]));

        expect(array_map(fn (ImportIssue $issue): array => [$issue->code, $issue->sceneId], $result->errors))->toBe([
            ['invalid_template_params', 's000'],
            ['invalid_template_params', 's001'],
            ['invalid_template_params', 's002'],
        ])
            ->and($result->errors[2]->message)->toContain('limite de 11 unidades de trabalho por import')
            ->and($result->errors[0]->path)->toBe('/scenes/0/visual/params/year');
    });

    it('decodes, guards and compiles a template used by 200 scenes once', function (): void {
        $counter = new ParseCounter;
        app()->instance(JsonSchemaValidator::class, new JsonSchemaValidator(fn (): SchemaParser => new CountingSchemaParser($counter)));
        $params = ['year' => '1853', 'label' => 'Otis'];

        $documents = SchemaDocument::createdCount();
        expect(importScript(scenesWithParams(1, $params))->ok)->toBeTrue()
            ->and(SchemaDocument::createdCount() - $documents)->toBe(1);
        $parsesForOneScene = $counter->templateParses();

        $counter->roots = [];
        $documents = SchemaDocument::createdCount();

        expect(importScript(scenesWithParams(200, $params))->ok)->toBeTrue()
            ->and(SchemaDocument::createdCount() - $documents)->toBe(1)
            ->and($counter->templateParses())->toBe($parsesForOneScene)
            ->and($parsesForOneScene)->toBeGreaterThan(0);
    });

    it('reports a bad template schema on every scene using it, guarding it once', function (): void {
        channelTimeline('{"$ref": "#"}');
        $documents = SchemaDocument::createdCount();

        $result = importScript(scenesWithParams(3, ['year' => '1853', 'label' => 'Otis']));

        expect(issueCodes($result))->toBe(array_fill(0, 3, 'invalid_template_schema'))
            ->and(array_map(fn (ImportIssue $issue): ?string => $issue->sceneId, $result->errors))->toBe(['s000', 's001', 's002'])
            ->and(SchemaDocument::createdCount() - $documents)->toBe(1);
    });
});

describe('keyword costs in the import budget (decision 62)', function (): void {
    it('rejects params that make a keyword expensive, fast, before Opis', function (string $schema, array $params): void {
        channelTimeline($schema);
        $json = scenesWithParams(1, $params);
        $started = hrtime(true);

        $result = importScript($json);

        // The budget message (not an Opis violation) shows the params never reached Opis.
        expect((hrtime(true) - $started) / 1e9)->toBeLessThan(2.0)
            ->and(issueCodes($result))->toBe(['invalid_template_params'])
            ->and($result->errors[0]->message)->toBe(BUDGET_EXHAUSTED_MESSAGE);
        assertNothingImported();
    })->with([
        'uniqueItems over 25 000 numbers' => [
            '{"properties": {"n": {"uniqueItems": true}}}',
            fn (): array => ['n' => range(1, 25_000)],
        ],
        '1 000 patterns × 5 000 properties' => [
            fn (): string => (string) json_encode(['patternProperties' => array_fill_keys(
                array_map(fn (int $i): string => "^p{$i}$", range(1, 1000)),
                true,
            )]),
            fn (): array => array_fill_keys(array_map(fn (int $i): string => "k{$i}", range(1, 5000)), 1),
        ],
        'enum of 20 000 over 99 999 items' => [
            fn (): string => (string) json_encode(['properties' => ['n' => ['items' => ['enum' => range(1, 20_000)]]]]),
            fn (): array => ['n' => array_fill(0, 99_999, 1)],
        ],
    ]);

    it('validates uniqueItems over 100 items with Opis', function (): void {
        channelTimeline('{"properties": {"n": {"uniqueItems": true}}}');

        expect(importScript(scenesWithParams(1, ['n' => range(1, 100)]))->ok)->toBeTrue();

        $result = importScript(scenesWithParams(1, ['n' => [...range(1, 99), 1]]));

        expect(issueCodes($result))->toBe(['invalid_template_params'])
            ->and($result->errors[0]->path)->toBe('/scenes/0/visual/params/n/99');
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
