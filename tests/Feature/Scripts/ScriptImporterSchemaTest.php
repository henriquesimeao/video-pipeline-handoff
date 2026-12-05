<?php

declare(strict_types=1);

use App\Domain\Scripts\ImportIssue;
use App\Models\Script;
use App\Models\ScriptRevision;
use Illuminate\Support\Str;
use Tests\Support\ScriptFixtures;

beforeEach(function (): void {
    ScriptFixtures::exampleChannel();
});

afterEach(function (): void {
    expect(Script::query()->count())->toBe(0)
        ->and(ScriptRevision::query()->count())->toBe(0);
});

describe('parse', function (): void {
    it('rejects invalid JSON with the parser message', function (): void {
        $result = importScript((string) file_get_contents(base_path('tests/Fixtures/scripts/invalid-syntax.json')));

        expect($result->ok)->toBeFalse()
            ->and(issueCodes($result))->toBe(['invalid_json'])
            ->and($result->errors[0]->message)->toBe('JSON inválido: Syntax error.')
            ->and($result->errors[0]->path)->toBeNull();
    });

    it('rejects an empty input', function (): void {
        expect(issueCodes(importScript('')))->toBe(['invalid_json']);
    });

    it('rejects a root that is not an object', function (string $json): void {
        $result = importScript($json);

        expect(issueCodes($result))->toBe(['root_not_object'])
            ->and($result->errors[0]->path)->toBeNull();
    })->with(['list' => '[1, 2]', 'string' => '"script"', 'null' => 'null']);
});

describe('schema version', function (): void {
    it('rejects a major other than 1', function (): void {
        $result = importScript(ScriptFixtures::mutated(fn (array $script): array => [...$script, 'schema_version' => '2.0.0']));

        expect(issueCodes($result))->toBe(['unsupported_schema_version'])
            ->and($result->errors[0]->path)->toBe('/schema_version')
            ->and($result->errors[0]->message)->toBe('Versão de contrato não suportada: 2.0.0. Versões aceitas: 1.x.y.');
    });

    it('reports a missing schema_version as a schema error', function (): void {
        $result = importScript(ScriptFixtures::mutated(function (array $script): array {
            unset($script['schema_version']);

            return $script;
        }));

        expect(issueCodes($result))->toBe(['schema_required'])
            ->and($result->errors[0]->path)->toBe('/schema_version');
    });
});

/**
 * Each case: mutation of the example, expected code, path, scene id and short id of the single error.
 */
dataset('schema error families', [
    'required (root)' => [fn (array $s): array => array_diff_key($s, ['title' => true]), 'schema_required', '/title', null],
    'required (scene)' => [function (array $s): array {
        unset($s['scenes'][3]['narration']);

        return $s;
    }, 'schema_required', '/scenes/3/narration', 's004'],
    'additionalProperties (root)' => [fn (array $s): array => [...$s, 'voice_id' => 'abc'], 'schema_additional_properties', '/voice_id', null],
    'additionalProperties (scene)' => [function (array $s): array {
        $s['scenes'][0]['voice'] = 'loud';

        return $s;
    }, 'schema_additional_properties', '/scenes/0/voice', 's001'],
    'pattern' => [fn (array $s): array => [...$s, 'channel_id' => 'not-a-uuid'], 'schema_pattern', '/channel_id', null],
    'enum' => [fn (array $s): array => [...$s, 'format' => 'medium'], 'schema_enum', '/format', null],
    'type' => [fn (array $s): array => [...$s, 'target_duration_sec' => '1500'], 'schema_type', '/target_duration_sec', null],
    'minLength' => [fn (array $s): array => [...$s, 'title' => ''], 'schema_min_length', '/title', null],
    'maxLength' => [fn (array $s): array => [...$s, 'title' => str_repeat('a', 101)], 'schema_max_length', '/title', null],
    'minimum' => [fn (array $s): array => [...$s, 'target_duration_sec' => 5], 'schema_minimum', '/target_duration_sec', null],
    'maximum' => [fn (array $s): array => [...$s, 'target_duration_sec' => 4000], 'schema_maximum', '/target_duration_sec', null],
    'format uri' => [function (array $s): array {
        $s['sources'][0]['url'] = 'https://exa mple.com/page';

        return $s;
    }, 'schema_format', '/sources/0/url', null],
    'format date' => [function (array $s): array {
        $s['sources'][1]['accessed_on'] = '2026-13-45';

        return $s;
    }, 'schema_format', '/sources/1/accessed_on', null],
    'uniqueItems' => [function (array $s): array {
        $s['seo']['tags'][] = 'physics';

        return $s;
    }, 'schema_unique_items', '/seo/tags/5', null],
    'minItems' => [fn (array $s): array => [...$s, 'scenes' => []], 'schema_min_items', '/scenes', null],
    'maxItems' => [function (array $s): array {
        $s['seo']['title_alternatives'] = ['a', 'b', 'c', 'd', 'e', 'f'];

        return $s;
    }, 'schema_max_items', '/seo/title_alternatives', null],
    'pattern (short)' => [function (array $s): array {
        $s['shorts'][0]['short_id'] = 'short-1';

        return $s;
    }, 'schema_pattern', '/shorts/0/short_id', 'short-1'],
    'if/then template requires template' => [function (array $s): array {
        unset($s['scenes'][1]['visual']['template']);

        return $s;
    }, 'schema_required', '/scenes/1/visual/template', 's002'],
    'if/then stock requires query' => [function (array $s): array {
        unset($s['scenes'][4]['visual']['query']);

        return $s;
    }, 'schema_required', '/scenes/4/visual/query', 's005'],
    'if/then ai_image requires prompt' => [function (array $s): array {
        $s['scenes'][4]['visual'] = ['type' => 'ai_image'];

        return $s;
    }, 'schema_required', '/scenes/4/visual/prompt', 's005'],
    'if/then ai_video requires prompt' => [function (array $s): array {
        $s['scenes'][4]['visual'] = ['type' => 'ai_video', 'query' => 'not used'];

        return $s;
    }, 'schema_required', '/scenes/4/visual/prompt', 's005'],
    'if/then short limits the duration' => [function (array $s): array {
        unset($s['shorts']);

        return [...$s, 'format' => 'short', 'target_duration_sec' => 600];
    }, 'schema_maximum', '/target_duration_sec', null],
    'if/then short has no shorts' => [fn (array $s): array => [...$s, 'format' => 'short', 'target_duration_sec' => 120], 'schema_max_items', '/shorts', null],
]);

it('maps each schema error family to an issue with its JSON Pointer', function (
    Closure $mutate,
    string $code,
    string $path,
    ?string $sceneOrShortId,
): void {
    $result = importScript(ScriptFixtures::mutated($mutate));

    expect($result->ok)->toBeFalse()
        ->and(issueCodes($result))->toBe([$code])
        ->and($result->errors[0]->path)->toBe($path)
        ->and($result->errors[0]->message)->not->toBeEmpty();

    $issue = $result->errors[0];
    if (str_starts_with($path, '/shorts/')) {
        expect($issue->shortId)->toBe($sceneOrShortId)->and($issue->sceneId)->toBeNull();
    } else {
        expect($issue->sceneId)->toBe($sceneOrShortId)->and($issue->shortId)->toBeNull();
    }
})->with('schema error families');

it('writes pt_BR messages for schema errors', function (Closure $mutate, string $message): void {
    $result = importScript(ScriptFixtures::mutated($mutate));

    expect($result->errors[0]->message)->toBe($message);
})->with([
    'required' => [fn (array $s): array => array_diff_key($s, ['topic' => true]), 'Campo obrigatório ausente: «topic».'],
    'additionalProperties' => [fn (array $s): array => [...$s, 'voice_id' => 'abc'], 'Campo não permitido: «voice_id». Campos extras na raiz precisam do prefixo x-.'],
    'pattern' => [fn (array $s): array => [...$s, 'language' => 'english'], '«language» tem formato inválido: esperado uma tag de idioma BCP 47 (ex.: en-US) (recebido: "english").'],
    'enum' => [fn (array $s): array => [...$s, 'renderer' => 'blender'], '«renderer» tem valor não permitido ("blender"). Valores aceitos: "hyperframes", "remotion".'],
    'type' => [fn (array $s): array => [...$s, 'target_duration_sec' => '1500'], '«target_duration_sec» deve ser número inteiro (recebido: texto).'],
    'minLength' => [fn (array $s): array => [...$s, 'title' => ''], '«title» não pode ficar vazio.'],
    'maxLength' => [fn (array $s): array => [...$s, 'title' => str_repeat('a', 101)], '«title» deve ter no máximo 100 caracteres (tem 101).'],
    'minimum' => [fn (array $s): array => [...$s, 'target_duration_sec' => 5], '«target_duration_sec» deve ser maior ou igual a 10 (recebido: 5).'],
    'format date' => [function (array $s): array {
        $s['sources'][1]['accessed_on'] = '2026-13-45';

        return $s;
    }, '«accessed_on» deve ser uma data válida no formato AAAA-MM-DD (recebido: "2026-13-45").'],
    'uniqueItems' => [function (array $s): array {
        $s['seo']['tags'][] = 'physics';

        return $s;
    }, '«tags» tem itens repetidos: "physics" aparece nos índices 2 e 5.'],
    'minItems' => [fn (array $s): array => [...$s, 'scenes' => []], '«scenes» precisa de pelo menos 1 item(ns) (tem 0).'],
    'visual type rule' => [function (array $s): array {
        unset($s['scenes'][1]['visual']['template']);

        return $s;
    }, 'Visual do tipo «template» exige o campo «template».'],
    'short duration rule' => [function (array $s): array {
        unset($s['shorts']);

        return [...$s, 'format' => 'short', 'target_duration_sec' => 600];
    }, 'No formato short, «target_duration_sec» deve ser menor ou igual a 180 (recebido: 600).'],
    'short without shorts rule' => [fn (array $s): array => [...$s, 'format' => 'short', 'target_duration_sec' => 120], 'Roteiros no formato short não podem ter «shorts» (tem 1).'],
]);

it('returns every schema error at once, with the scene of each', function (): void {
    $result = importScript(ScriptFixtures::mutated(function (array $script): array {
        $script['title'] = '';
        unset($script['scenes'][2]['narration']);
        $script['scenes'][5]['visual']['type'] = 'hologram';
        $script['shorts'][0]['scene_ids'] = [];

        return $script;
    }));

    $locations = array_map(
        fn (ImportIssue $issue): array => [$issue->code, $issue->path, $issue->sceneId, $issue->shortId],
        $result->errors,
    );

    expect($locations)->toEqualCanonicalizing([
        ['schema_min_length', '/title', null, null],
        ['schema_required', '/scenes/2/narration', 's003', null],
        ['schema_enum', '/scenes/5/visual/type', 's006', null],
        ['schema_min_items', '/shorts/0/scene_ids', null, 'sh01'],
    ]);
});

it('reports only the missing type for a visual without type', function (): void {
    $result = importScript(ScriptFixtures::mutated(function (array $script): array {
        $script['scenes'][4]['visual'] = new stdClass;

        return $script;
    }));

    expect(issueCodes($result))->toBe(['schema_required'])
        ->and($result->errors[0]->path)->toBe('/scenes/4/visual/type');
});

it('reports only the missing format, not the short rules, when format is absent', function (): void {
    $result = importScript(ScriptFixtures::mutated(fn (array $script): array => array_diff_key($script, ['format' => true])));

    expect(issueCodes($result))->toBe(['schema_required'])
        ->and($result->errors[0]->path)->toBe('/format');
});

it('stops at schema errors before checking business rules', function (): void {
    $result = importScript(ScriptFixtures::mutated(fn (array $script): array => [
        ...$script,
        'channel_id' => (string) Str::uuid7(),
        'language' => 'pt-BR',
        'title' => '',
    ]));

    expect(issueCodes($result))->toBe(['schema_min_length']);
});
