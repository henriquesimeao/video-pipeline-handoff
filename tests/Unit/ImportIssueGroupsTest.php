<?php

declare(strict_types=1);

use App\Domain\Scripts\ImportIssue;
use App\Filament\Resources\Scripts\Support\ImportIssueGroups;

/**
 * @param  list<array<string, mixed>>  $groups
 * @return array<string, list<string>> label → issue codes
 */
function groupedCodes(array $groups): array
{
    $codes = [];
    foreach ($groups as $group) {
        $codes[$group['label']] = array_map(fn (array $issue): string => $issue['code'], $group['issues']);
    }

    return $codes;
}

it('puts general issues first, then scenes in scene order, then shorts', function (): void {
    $groups = ImportIssueGroups::group([
        new ImportIssue('unknown_template', 'm', '/scenes/5/visual/template', 's006'),
        new ImportIssue('unknown_scene_in_short', 'm', '/shorts/0/scene_ids/1', null, 'sh01'),
        new ImportIssue('language_mismatch', 'm', '/language'),
        new ImportIssue('unknown_source', 'm', '/scenes/1/source_ids/0', 's002'),
        new ImportIssue('duplicate_payload', 'm'),
        new ImportIssue('invalid_template_params', 'm', '/scenes/5/visual/params/year', 's006'),
        new ImportIssue('root_not_object', 'm', ''),
    ]);

    expect(array_column($groups, 'key'))->toBe(['general', 'scene:s002', 'scene:s006', 'short:sh01'])
        ->and(groupedCodes($groups))->toBe([
            'Gerais' => ['language_mismatch', 'duplicate_payload', 'root_not_object'],
            'Cena s002' => ['unknown_source'],
            'Cena s006' => ['unknown_template', 'invalid_template_params'],
            'Short sh01' => ['unknown_scene_in_short'],
        ]);
});

it('shows invalid_template_schema among the general issues, once per template', function (): void {
    $message = 'O params_schema do template «timeline» é inválido (x). Corrija o template no painel.';

    $groups = ImportIssueGroups::group([
        new ImportIssue('invalid_template_schema', $message, '/scenes/1/visual/params', 's002'),
        new ImportIssue('invalid_template_schema', $message, '/scenes/4/visual/params', 's005'),
        new ImportIssue('invalid_template_schema', 'other template', '/scenes/2/visual/params', 's003'),
    ]);

    expect(groupedCodes($groups))->toBe(['Gerais' => ['invalid_template_schema', 'invalid_template_schema']])
        ->and(array_column($groups[0]['issues'], 'message'))->toBe([$message, 'other template']);
});

it('groups a repeated scene id with the scene that first used it', function (): void {
    $groups = ImportIssueGroups::group([
        new ImportIssue('unknown_template', 'm', '/scenes/1/visual/template', 's002'),
        new ImportIssue('duplicate_scene_id', 'm', '/scenes/5/scene_id', 's002'),
    ]);

    expect(groupedCodes($groups))->toBe(['Cena s002' => ['unknown_template', 'duplicate_scene_id']]);
});

it('labels scenes and shorts without id by position', function (): void {
    $groups = ImportIssueGroups::group([
        new ImportIssue('schema_required', 'm', '/scenes/3'),
        new ImportIssue('schema_required', 'm', '/shorts/0'),
    ]);

    expect(array_column($groups, 'label'))->toBe(['Cena nº 4 (sem scene_id)', 'Short nº 1 (sem short_id)']);
});

it('accepts the arrays stored in script_revisions.warnings', function (): void {
    $warning = new ImportIssue('unknown_pose', 'Pose «x» não existe.', '/scenes/2/character/pose', 's003');

    $groups = ImportIssueGroups::group([$warning->toArray()]);

    expect($groups)->toBe([[
        'key' => 'scene:s003',
        'label' => 'Cena s003',
        'issues' => [$warning->toArray()],
    ]])
        ->and(ImportIssueGroups::locationOf($warning->toArray()))->toBe('Cena s003')
        ->and(ImportIssueGroups::locationOf(new ImportIssue('duration_mismatch', 'm', '/target_duration_sec')))->toBe('Gerais');
});

it('returns no groups without issues', function (): void {
    expect(ImportIssueGroups::group([]))->toBe([]);
});
