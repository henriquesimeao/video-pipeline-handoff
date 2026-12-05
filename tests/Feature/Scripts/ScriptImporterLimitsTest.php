<?php

declare(strict_types=1);

use App\Domain\Scripts\ImportIssue;
use App\Domain\Scripts\ImportResult;
use App\Domain\Scripts\SchemaWorkBudget;
use App\Models\Channel;
use App\Models\Script;
use App\Models\Template;
use Tests\Support\ScriptFixtures;

/*
 * Final hardening of the import (T04e, decision 65): size caps before the contract, one compiled schema per
 * template, the 1 000 000-unit default budget and the regex backtrack limit.
 */

beforeEach(function (): void {
    ScriptFixtures::exampleChannel();
});

/**
 * The example with `$count` scenes (ids from s000) copied from s005 (stock visual), or with `$visual` when
 * given; the short uses only s000. `$mutate` changes the result further.
 *
 * @param  array<string, mixed>|null  $visual
 * @param  (callable(array<string, mixed>): array<string, mixed>)|null  $mutate
 */
function cappedScript(int $count, ?array $visual = null, ?callable $mutate = null): string
{
    return ScriptFixtures::mutated(function (array $s) use ($count, $visual, $mutate): array {
        $base = $s['scenes'][4];
        unset($base['source_ids']);
        $s['scenes'] = array_map(
            fn (int $i): array => [...$base, 'scene_id' => sprintf('s%03d', $i), 'visual' => $visual ?? $base['visual']],
            range(0, $count - 1),
        );
        $s['shorts'] = array_map(fn (array $short): array => [...$short, 'scene_ids' => ['s000']], $s['shorts']);

        return $mutate === null ? $s : $mutate($s);
    });
}

/**
 * @return list<array{string, ?string, string}>
 */
function capIssues(ImportResult $result): array
{
    return array_map(fn (ImportIssue $issue): array => [$issue->code, $issue->path, $issue->message], $result->errors);
}

function overrideTemplate(string $key, string $schema): void
{
    Template::factory()->for(Channel::query()->findOrFail(ScriptFixtures::EXAMPLE_CHANNEL_ID))->create([
        'key' => $key,
        'params_schema' => json_decode($schema, false, 512, JSON_THROW_ON_ERROR),
    ]);
}

/**
 * Seconds `$callback` takes.
 */
function secondsFor(callable $callback): float
{
    $started = hrtime(true);
    $callback();

    return (hrtime(true) - $started) / 1e9;
}

describe('size caps before the contract (review H2)', function (): void {
    it('accepts 1 000 scenes and rejects 1 001 before the contract', function (): void {
        expect(importScript(cappedScript(1000))->ok)->toBeTrue();

        $result = importScript(cappedScript(1001));

        expect(capIssues($result))->toBe([['too_many_items', '/scenes', '«scenes» tem 1001 itens; o máximo é 1000.']])
            ->and(Script::query()->count())->toBe(1);
    });

    it('accepts 100 tags and rejects 101', function (): void {
        $tags = fn (int $n): callable => function (array $s) use ($n): array {
            $s['seo']['tags'] = array_map(fn (int $i): string => "tag {$i}", range(1, $n));

            return $s;
        };

        expect(importScript(cappedScript(1, mutate: $tags(100)))->ok)->toBeTrue()
            ->and(capIssues(importScript(cappedScript(1, mutate: $tags(101)))))
            ->toBe([['too_many_items', '/seo/tags', '«seo.tags» tem 101 itens; o máximo é 100.']]);
    });

    it('accepts 50 sources in a scene and rejects 51', function (): void {
        $sources = fn (int $n): callable => function (array $s) use ($n): array {
            $ids = array_map(fn (int $i): string => sprintf('src%02d', $i), range(1, $n));
            $s['sources'] = array_map(fn (string $id): array => ['source_id' => $id, 'title' => $id, 'url' => "https://example.com/{$id}"], $ids);
            $s['scenes'][0]['source_ids'] = $ids;

            return $s;
        };

        expect(importScript(cappedScript(2, mutate: $sources(50)))->ok)->toBeTrue();

        $result = importScript(cappedScript(2, mutate: $sources(51)));

        expect(capIssues($result))->toBe([['too_many_items', '/scenes/0/source_ids', '«source_ids» tem 51 itens; o máximo é 50.']])
            ->and($result->errors[0]->sceneId)->toBe('s000');
    });

    it('accepts 200 scenes in a short and rejects 201', function (): void {
        $short = fn (int $n): callable => function (array $s) use ($n): array {
            $s['shorts'][0]['scene_ids'] = array_map(fn (int $i): string => sprintf('s%03d', $i), range(0, $n - 1));

            return $s;
        };

        expect(importScript(cappedScript(201, mutate: $short(200)))->ok)->toBeTrue();

        $result = importScript(cappedScript(201, mutate: $short(201)));

        expect(capIssues($result))->toBe([['too_many_items', '/shorts/0/scene_ids', '«scene_ids» tem 201 itens; o máximo é 200.']])
            ->and($result->errors[0]->shortId)->toBe('sh01');
    });

    it('reports every list over its cap together, fast, without validating the contract', function (): void {
        // 20 000 tags would cost the contract's uniqueItems 2·10⁸ comparisons.
        $json = cappedScript(1, mutate: function (array $s): array {
            $s['seo']['tags'] = array_fill(0, 20_000, 'same');
            $s['scenes'][0]['source_ids'] = array_fill(0, 51, 'not a source id');
            $s['title'] = '';

            return $s;
        });
        $result = null;

        expect(secondsFor(function () use ($json, &$result): void {
            $result = importScript($json);
        }))->toBeLessThan(1.0)
            ->and(capIssues($result))->toBe([
                ['too_many_items', '/seo/tags', '«seo.tags» tem 20000 itens; o máximo é 100.'],
                ['too_many_items', '/scenes/0/source_ids', '«source_ids» tem 51 itens; o máximo é 50.'],
            ]);
    });

    it('leaves lists that are not JSON lists to the contract', function (): void {
        $result = importScript(cappedScript(1, mutate: function (array $s): array {
            $s['seo']['tags'] = new stdClass;

            return $s;
        }));

        expect(issueCodes($result))->toBe(['schema_type']);
    });
});

describe('templates compiled once per import (review H1)', function (): void {
    it('imports 1 000 scenes sharing a template of ~1 500 subschemas fast', function (): void {
        $defs = array_fill_keys(array_map(fn (int $i): string => "d{$i}", range(0, 1497)), ['type' => 'string', 'minLength' => 1]);
        overrideTemplate('timeline', (string) json_encode([
            'type' => 'object',
            '$defs' => $defs,
            'properties' => ['year' => ['$ref' => '#/$defs/d0'], 'label' => ['$ref' => '#/$defs/d1']],
        ]));
        $json = cappedScript(1000, ['type' => 'template', 'template' => 'timeline', 'params' => ['year' => '1853', 'label' => 'Otis']]);
        $result = null;

        expect(secondsFor(function () use ($json, &$result): void {
            $result = importScript($json);
        }))->toBeLessThan(5.0)
            ->and($result->ok)->toBeTrue();
    });
});

describe('default budget of 1 000 000 units (review M4)', function (): void {
    it('runs a synthetic worst case of 1 000 000 units in under 10 s', function (string $schema, mixed $params, int $scenes, int $unitsPerScene): void {
        overrideTemplate('timeline', $schema);
        $json = cappedScript($scenes, ['type' => 'template', 'template' => 'timeline', 'params' => $params]);

        expect((new SchemaWorkBudget)->workUsed(json_decode($schema), json_decode((string) json_encode($params)), PHP_INT_MAX))
            ->toBe($unitsPerScene);

        $result = null;
        $seconds = secondsFor(function () use ($json, &$result): void {
            $result = importScript($json);
        });

        fwrite(STDERR, sprintf("\n  worst case %s units: %.2f s\n", number_format($scenes * $unitsPerScene), $seconds));

        expect($scenes * $unitsPerScene)->toBeLessThanOrEqual(1_000_000)
            ->and($scenes * $unitsPerScene)->toBeGreaterThan(999_000)
            ->and($result->ok)->toBeTrue()
            ->and($seconds)->toBeLessThan(10.0);
    })->with([
        // Root, one key of properties, `v`, 9 997 enum entries (Opis compares up to the last one).
        'enum entries, 100 scenes' => [
            fn (): string => (string) json_encode(['type' => 'object', 'properties' => ['v' => ['enum' => range(0, 9996)]]]),
            ['v' => 9996],
            100,
            10_000,
        ],
        // Root, its `$ref` and 11 levels of a doubling `allOf`: 8 190 full schema applications per scene.
        'schema applications, 122 scenes' => [
            function (): string {
                $defs = ['l11' => ['type' => 'object']];
                for ($level = 10; $level >= 0; $level--) {
                    $next = '#/$defs/l'.($level + 1);
                    $defs["l{$level}"] = ['allOf' => [['$ref' => $next], ['$ref' => $next]]];
                }

                return (string) json_encode(['$defs' => $defs, '$ref' => '#/$defs/l0']);
            },
            ['year' => '1853'],
            122,
            8190,
        ],
    ]);

    it('passes a realistic labeled_diagram: 17 scenes of 20 labels with an enum of 300 icons', function (): void {
        $icons = array_map(fn (int $i): string => "icon_{$i}", range(1, 300));
        $schema = (string) json_encode([
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['diagram', 'labels'],
            'properties' => [
                'diagram' => ['type' => 'string', 'pattern' => '^[a-z0-9_]+$'],
                'labels' => ['type' => 'array', 'maxItems' => 20, 'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['text', 'icon'],
                    'properties' => ['text' => ['type' => 'string', 'maxLength' => 60], 'icon' => ['enum' => $icons]],
                ]],
            ],
        ]);
        overrideTemplate('labeled_diagram', $schema);
        $params = [
            'diagram' => 'safety_brake',
            'labels' => array_map(fn (int $i): array => ['text' => "Label {$i}", 'icon' => 'icon_'.(300 - $i)], range(1, 20)),
        ];

        // 6 209 units per scene, 105 553 in total: over the previous default of 100 000.
        expect(17 * (new SchemaWorkBudget)->workUsed(json_decode($schema), json_decode((string) json_encode($params)), PHP_INT_MAX))
            ->toBe(105_553)
            ->and(importScript(cappedScript(17, ['type' => 'template', 'template' => 'labeled_diagram', 'params' => $params]))->ok)
            ->toBeTrue();
    });
});

describe('regex backtracking in template patterns (review M5)', function (): void {
    it('fails adversarial strings fast as invalid, and restores the backtrack limit', function (): void {
        overrideTemplate('timeline', '{"properties": {"labels": {"items": {"type": "string", "pattern": "^(\\\\w+\\\\s?)*$"}}}}');
        // ~1.5 ms per match with the default limit of 1 000 000 (about 15 s here); ~0.02 ms with 10 000.
        $labels = array_fill(0, 50, str_repeat('a', 30).'!');
        $json = cappedScript(200, ['type' => 'template', 'template' => 'timeline', 'params' => ['labels' => $labels]]);
        $before = ini_get('pcre.backtrack_limit');
        $result = null;

        expect(secondsFor(function () use ($json, &$result): void {
            $result = importScript($json);
        }))->toBeLessThan(2.0)
            ->and(array_unique(issueCodes($result)))->toBe(['invalid_template_params'])
            ->and($result->errors[0]->path)->toBe('/scenes/0/visual/params/labels/0')
            ->and($result->errors[0]->message)->toContain('formato inválido')
            ->and(ini_get('pcre.backtrack_limit'))->toBe($before);
    });

    it('restores the backtrack limit when Opis throws', function (): void {
        // The guard accepts an unresolved `$ref` at import; Opis throws when it reaches it.
        overrideTemplate('timeline', '{"properties": {"year": {"$ref": "#/$defs/missing"}}}');
        $before = ini_get('pcre.backtrack_limit');

        $result = importScript(ScriptFixtures::exampleJson());

        expect(issueCodes($result))->toBe(['invalid_template_schema'])
            ->and(ini_get('pcre.backtrack_limit'))->toBe($before);
    });
});
