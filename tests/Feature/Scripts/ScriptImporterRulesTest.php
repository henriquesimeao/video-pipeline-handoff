<?php

declare(strict_types=1);

use App\Domain\Scripts\ImportIssue;
use App\Models\Channel;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Template;
use Tests\Support\ScriptFixtures;

beforeEach(function (): void {
    $this->channel = ScriptFixtures::exampleChannel();
});

/**
 * Nothing is persisted when the import has errors.
 */
afterEach(function (): void {
    expect(Script::query()->count())->toBe(0)
        ->and(ScriptRevision::query()->count())->toBe(0);
});

describe('channel', function (): void {
    it('rejects an unknown channel', function (): void {
        $result = importScript(ScriptFixtures::mutated(fn (array $s): array => [...$s, 'channel_id' => '019af3c2-0000-7000-8000-000000000000']));

        expect(issueCodes($result))->toBe(['channel_not_found'])
            ->and($result->errors[0]->path)->toBe('/channel_id');
    });

    it('rejects a soft-deleted channel', function (): void {
        $this->channel->delete();

        expect(issueCodes(importScript(ScriptFixtures::exampleJson())))->toBe(['channel_not_found']);
    });

    it('rejects a language different from the channel (decision 26)', function (): void {
        $result = importScript(ScriptFixtures::mutated(fn (array $s): array => [...$s, 'language' => 'pt-BR']));

        expect(issueCodes($result))->toBe(['language_mismatch'])
            ->and($result->errors[0]->path)->toBe('/language')
            ->and($result->errors[0]->message)->toBe('Idioma do roteiro (pt-BR) diferente do idioma do canal «Canal Exemplo» (en-US).');
    });
});

/**
 * Each case: mutation of the example and the single expected error [code, path, sceneId, shortId].
 */
dataset('reference errors', [
    'duplicate scene_id' => [function (array $s): array {
        $s['scenes'][2]['scene_id'] = 's002';
        $s['shorts'][0]['scene_ids'] = ['s002'];

        return $s;
    }, ['duplicate_scene_id', '/scenes/2/scene_id', 's002', null]],
    'duplicate source_id' => [function (array $s): array {
        $s['sources'][1]['source_id'] = 'src01';
        $s['scenes'][3]['source_ids'] = ['src01'];

        return $s;
    }, ['duplicate_source_id', '/sources/1/source_id', null, null]],
    'duplicate short_id' => [function (array $s): array {
        $s['shorts'][] = ['short_id' => 'sh01', 'title' => 'Counterweights', 'scene_ids' => ['s004']];

        return $s;
    }, ['duplicate_short_id', '/shorts/1/short_id', null, 'sh01']],
    'unknown scene in short' => [function (array $s): array {
        $s['shorts'][0]['scene_ids'] = ['s002', 's099'];

        return $s;
    }, ['unknown_scene_in_short', '/shorts/0/scene_ids/1', null, 'sh01']],
    'unknown source' => [function (array $s): array {
        $s['scenes'][1]['source_ids'] = ['src09'];

        return $s;
    }, ['unknown_source', '/scenes/1/source_ids/0', 's002', null]],
    'source cited without sources' => [function (array $s): array {
        unset($s['sources']);
        unset($s['scenes'][2]['source_ids'], $s['scenes'][3]['source_ids']);

        return $s;
    }, ['unknown_source', '/scenes/1/source_ids/0', 's002', null]],
    'unknown template (decision 34)' => [function (array $s): array {
        $s['scenes'][1]['visual']['template'] = 'map_zoom';

        return $s;
    }, ['unknown_template', '/scenes/1/visual/template', 's002', null]],
]);

it('rejects broken references inside the script', function (Closure $mutate, array $expected): void {
    $result = importScript(ScriptFixtures::mutated($mutate));

    expect($result->ok)->toBeFalse()
        ->and(array_map(
            fn (ImportIssue $issue): array => [$issue->code, $issue->path, $issue->sceneId, $issue->shortId],
            $result->errors,
        ))->toBe([$expected]);
})->with('reference errors');

describe('template params (decision 26)', function (): void {
    it('reports one issue per params error, with its path', function (): void {
        $result = importScript(ScriptFixtures::mutated(function (array $s): array {
            $s['scenes'][1]['visual']['params'] = ['year' => 1850, 'caption' => 'x'];

            return $s;
        }));

        expect(array_map(fn (ImportIssue $issue): array => [$issue->code, $issue->path, $issue->sceneId], $result->errors))
            ->toEqualCanonicalizing([
                ['invalid_template_params', '/scenes/1/visual/params/label', 's002'],
                ['invalid_template_params', '/scenes/1/visual/params/caption', 's002'],
                ['invalid_template_params', '/scenes/1/visual/params/year', 's002'],
            ]);

        $messages = array_map(fn (ImportIssue $issue): string => $issue->message, $result->errors);
        expect($messages)->toContain('Parâmetros do template «timeline»: «year» deve ser texto (recebido: número inteiro).');
    });

    it('validates missing params as an empty object', function (): void {
        $result = importScript(ScriptFixtures::mutated(function (array $s): array {
            unset($s['scenes'][3]['visual']['params']);

            return $s;
        }));

        expect(issueCodes($result))->toBe(['invalid_template_params'])
            ->and($result->errors[0]->path)->toBe('/scenes/3/visual/params/diagram')
            ->and($result->errors[0]->sceneId)->toBe('s004');
    });

    it('validates params against the channel template that overrides the global one', function (): void {
        Template::factory()->for($this->channel)->create([
            'key' => 'timeline',
            'params_schema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['decade'],
                'properties' => ['decade' => ['type' => 'integer']],
            ],
        ]);

        $result = importScript(ScriptFixtures::exampleJson());

        expect(array_map(fn (ImportIssue $issue): ?string => $issue->path, $result->errors))
            ->toEqualCanonicalizing([
                '/scenes/1/visual/params/decade',
                '/scenes/1/visual/params/year',
                '/scenes/1/visual/params/label',
            ])
            ->and(array_unique(issueCodes($result)))->toBe(['invalid_template_params']);
    });

    it('keeps using the global template on other channels', function (): void {
        $other = Channel::factory()->create(['language' => 'en-US']);
        Template::factory()->for($other)->create([
            'key' => 'timeline',
            'params_schema' => ['type' => 'object', 'required' => ['decade']],
        ]);

        expect(importScript(ScriptFixtures::mutated(function (array $s): array {
            $s['scenes'][1]['visual']['params'] = ['year' => '1850s'];

            return $s;
        }))->errors[0]->path)->toBe('/scenes/1/visual/params/label');
    });

    it('reports a template whose params_schema is not a valid schema', function (): void {
        Template::factory()->for($this->channel)->create(['key' => 'timeline', 'params_schema' => ['type' => 12]]);

        $result = importScript(ScriptFixtures::exampleJson());

        expect(issueCodes($result))->toBe(['invalid_template_schema'])
            ->and($result->errors[0]->path)->toBe('/scenes/1/visual/params')
            ->and($result->errors[0]->sceneId)->toBe('s002')
            ->and($result->errors[0]->message)->toStartWith('O params_schema do template «timeline» é inválido');
    });

    it('never resolves references outside the template schema', function (): void {
        Template::factory()->for($this->channel)->create([
            'key' => 'timeline',
            'params_schema' => ['$ref' => 'file:///etc/passwd'],
        ]);

        expect(issueCodes(importScript(ScriptFixtures::exampleJson())))->toBe(['invalid_template_schema']);
    });

    it('reports a self-referencing params_schema instead of recursing forever (review M2)', function (string $schema, string $reason): void {
        Template::factory()->for($this->channel)->create(['key' => 'timeline', 'params_schema' => json_decode($schema)]);

        $result = importScript(ScriptFixtures::exampleJson());

        expect(issueCodes($result))->toBe(['invalid_template_schema'])
            ->and($result->errors[0]->message)->toBe("O params_schema do template «timeline» é inválido ({$reason}). Corrija o template no painel.");
    })->with([
        'root $ref' => [
            '{"$ref": "#"}',
            'referência circular: «#» volta a ser aplicado ao mesmo valor sem fim',
        ],
        '$defs referencing itself' => [
            '{"$defs": {"a": {"$ref": "#/$defs/a"}}, "$ref": "#/$defs/a"}',
            'referência circular: «#/$defs/a» volta a ser aplicado ao mesmo valor sem fim',
        ],
        'anchor inside anyOf' => [
            '{"$defs": {"n": {"$anchor": "n", "anyOf": [{"type": "string"}, {"$ref": "#n"}]}}, "$ref": "#n"}',
            'referência circular: «#/$defs/n» volta a ser aplicado ao mesmo valor sem fim',
        ],
        'property referencing itself' => [
            '{"type": "object", "properties": {"year": {"$ref": "#/properties/year"}}}',
            'referência circular: «#/properties/year» volta a ser aplicado ao mesmo valor sem fim',
        ],
        '$dynamicRef' => [
            '{"$dynamicAnchor": "node", "properties": {"year": {"$dynamicRef": "#node"}}}',
            '«$dynamicRef» não é suportado em params_schema',
        ],
        'reference by URI' => [
            '{"$id": "https://example.com/t", "properties": {"year": {"$ref": "https://example.com/t"}}}',
            'a referência «https://example.com/t» não é suportada; use apenas referências internas (#, #/… ou #âncora)',
        ],
        'references multiplying on the same value' => [
            (string) json_encode([
                '$defs' => array_combine(
                    array_map(fn (int $i): string => "a{$i}", range(0, 19)),
                    array_map(fn (int $i): array => ['allOf' => [['$ref' => '#/$defs/a'.($i + 1)], ['$ref' => '#/$defs/a'.($i + 1)]]], range(0, 19)),
                ) + ['a20' => ['type' => 'object']],
                '$ref' => '#/$defs/a0',
            ]),
            'as referências de «#» se multiplicam demais (mais de 10000 aplicações ao mesmo valor)',
        ],
        'very long reference chain' => [
            (string) json_encode([
                '$defs' => array_combine(
                    array_map(fn (int $i): string => "a{$i}", range(0, 2499)),
                    array_map(fn (int $i): array => ['$ref' => '#/$defs/a'.($i + 1)], range(0, 2499)),
                ),
                '$ref' => '#/$defs/a0',
            ]),
            'o schema é grande demais (mais de 2000 subschemas)',
        ],
    ]);

    it('still validates with a recursive params_schema that descends into the data', function (): void {
        Template::factory()->for($this->channel)->create([
            'key' => 'timeline',
            'params_schema' => json_decode('{
                "$defs": {"node": {"type": "object", "properties": {"year": {"type": "string"}, "children": {"type": "array", "items": {"$ref": "#/$defs/node"}}}}},
                "$ref": "#/$defs/node"
            }'),
        ]);

        $result = importScript(ScriptFixtures::mutated(function (array $s): array {
            $s['scenes'][1]['visual']['params'] = ['year' => '1850s', 'children' => [['year' => 1853]]];

            return $s;
        }));

        expect(issueCodes($result))->toBe(['invalid_template_params'])
            ->and($result->errors[0]->path)->toBe('/scenes/1/visual/params/children/0/year');
    });

    it('rejects a template whose only definition is a soft-deleted global', function (): void {
        Template::query()->whereNull('channel_id')->where('key', 'timeline')->sole()->delete();

        $result = importScript(ScriptFixtures::exampleJson());

        expect(issueCodes($result))->toBe(['unknown_template'])
            ->and($result->errors[0]->path)->toBe('/scenes/1/visual/template');
    });
});

it('returns every business error together, each with its scene or short', function (): void {
    $result = importScript(ScriptFixtures::mutated(function (array $s): array {
        $s['language'] = 'es-ES';
        $s['revision'] = 3;
        $s['scenes'][2]['visual']['template'] = 'unknown_one';
        $s['scenes'][3]['source_ids'] = ['src07'];
        $s['shorts'][0]['scene_ids'] = ['s002', 's050'];

        return $s;
    }));

    expect(array_map(fn (ImportIssue $issue): array => [$issue->code, $issue->sceneId, $issue->shortId], $result->errors))
        ->toEqualCanonicalizing([
            ['language_mismatch', null, null],
            ['revision_without_script', null, null],
            ['unknown_template', 's003', null],
            ['unknown_source', 's004', null],
            ['unknown_scene_in_short', null, 'sh01'],
        ]);
});
